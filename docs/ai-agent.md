# AI Phone Agent: Access Token & Booking

The AI phone agent (the `ai-agent` SIP voice service) books appointments for callers through the **same staff API** the receptionist uses. It signs in as a dedicated **service account**, `AI Booking Agent` (`ai-agent@gurunanak.system`, role `ai_agent`), using **one long-lived token** that an admin generates in **Settings**.

- The service account can't log in with a password. Its only way in is the token.
- Appointments it books get **`channel: "ai_agent"`**, and new callers it registers get **`source: "ai_agent"`**. Staff can filter them with `GET /appointments?channel=ai_agent`.
- The token **doesn't expire after 7 days** like normal logins. It lasts until it's rotated or revoked, or until an optional expiry date.
- Every generate and revoke is audited (`ai_agent_token_generated`, `ai_agent_token_revoked`, tagged `security`). The token value is never stored in the audit log.

## What the agent may do (role `ai_agent`)

| Permission | Used for |
|---|---|
| `departments.view`, `schedules.view` | departments, doctors, free slots |
| `patients.view`, `patients.create` | find the caller by phone, register new callers |
| `appointments.view`, `appointments.create` | book and look up appointments |
| `appointments.cancel`, `appointments.reschedule` | cancel or move an appointment on the caller's request |

Anything else returns **403**: visits, triage, lab, billing and settings, including the agent's own token. Admins can change its permissions in the role matrix (`config/rbac.php`, or the roles screen).

## Settings: manage the token

All three endpoints need `settings.update` (hospital admin, super admin).

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/settings/ai-agent/token` | Status: whether a token exists, when it was created, last used and expires. **Never returns the token itself.** |
| POST | `/api/v1/settings/ai-agent/token` | **Generate** a token. If one exists, this **rotates** it and the old one stops working immediately. |
| DELETE | `/api/v1/settings/ai-agent/token` | **Revoke**: the agent can no longer call the API |

### POST `/settings/ai-agent/token`

| Field | Rules |
|---|---|
| `expires_in_days` | optional, 1–730. Leave it out for a token that never expires. Rotate it periodically instead. |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/settings/ai-agent/token \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $ADMIN_TOKEN" \
  -d '{"expires_in_days":365}'
```

**201:**

```json
{
  "success": true,
  "message": "AI agent token generated. Copy this token now: it will not be shown again.",
  "data": {
    "token": "12|q8Zr0kM2...",
    "configured": true,
    "created_at": "2026-11-29T12:00:00+03:00",
    "last_used_at": null,
    "expires_at": "2027-11-29T12:00:00+03:00",
    "expired": false,
    "account": { "name": "AI Booking Agent", "email": "ai-agent@gurunanak.system", "status": "active" },
    "usage": { "base_url": "https://nanak-api.techlup.co.ke/api/v1", "header": "Authorization: Bearer <token>" }
  }
}
```

When a token already existed, the message reads: `"New AI agent token generated. The previous token no longer works. Copy this token now: it will not be shown again."`

**Settings page UX:**
- Show the status from `GET`: "Last used 2 minutes ago", "Expires 29 Nov 2027".
- Provide a **Generate / Rotate** button. Confirm before rotating, because the running agent disconnects until you update its config.
- Show the token **once** in a copy box.
- Provide a **Revoke** button.

### DELETE `/settings/ai-agent/token`

**200:**
- message: `"AI agent token revoked. The agent can no longer book appointments."`
- data: status with `configured: false`

**404** `"There is no AI agent token to revoke."`

Suspending the service account (`PATCH /users/{id}/status` with `{"status":"suspended"}`) also disables the token immediately.

## Configure the agent

Put the token in the agent's `.env`, which is git-ignored and never committed:

```env
HMS_API_BASE_URL=https://nanak-api.techlup.co.ke/api/v1
HMS_API_TOKEN=12|q8Zr0kM2...
```

On every request, send `Authorization: Bearer $HMS_API_TOKEN` and `Accept: application/json`. A **401** means the token was rotated, revoked or expired. The agent should apologise to the caller, take a message, and alert staff.

## Booking flow for a phone call

| Step | Call | Notes |
|---|---|---|
| 0 | `GET /auth/me` | at start-up: check the token. `roles` must be `["ai_agent"]` |
| 1 | `GET /departments` | match "I need to see a doctor for my child" to `paediatrics` |
| 2 | `GET /patients?q=0722111222` | find the caller by phone, in any format. Confirm their name and date of birth before using a record |
| 3 | `GET /availability?department=general-opd&date_from=2026-11-30&date_to=2026-12-01` | read 2–3 free slots to the caller (see [departments-schedules.md](departments-schedules.md)) |
| 4 | `POST /appointments` | book. Use `patient_id` for a known caller, or an inline `patient` object for a new one (see below) |
| 5 | `GET /appointments?patient=…` / `GET /appointments/{id}` | "when is my appointment?" |
| 6 | `POST /appointments/{id}/reschedule` `{start_at}` · `POST /appointments/{id}/cancel` `{reason}` | on the caller's request |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/appointments \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $HMS_API_TOKEN" \
  -d '{
    "patient": { "first_name": "Juma", "last_name": "Hassan", "phone": "0722 111 222", "date_of_birth": "1985-02-01" },
    "department": "general-opd",
    "start_at": "2026-11-30T08:00:00+03:00",
    "reason": "Cough for a week"
  }'
```

**201** `"Appointment booked."` returns the appointment object with `channel: "ai_agent"`. Read the `reference` back to the caller.

If a caller with the same phone, date of birth and first name already exists, that record is reused, so no duplicate is created. All the booking rules, conflicts (409 when the slot was just taken; offer another slot), fees and messages are as documented in [appointments.md](appointments.md).
