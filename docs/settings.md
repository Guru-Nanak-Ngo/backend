# Admin Settings

Admin-editable configuration, grouped by area. The schema (types, defaults, limits, labels) lives in `config/settings.php`. Values that were never set fall back to their defaults.

| Group | Purpose | View permission | Update permission |
|---|---|---|---|
| `hospital` | Name, contacts, public booking page link | `settings.view` | `settings.update` |
| `appointments` | Booking rules: approval, notice, cancellation, limits | `settings.view` | `settings.update` |
| `billing` | Appointment charges on/off, payment timing, default fee | `billing.view` | `settings.manage_payments` |
| `mpesa` | Daraja STK push credentials | `settings.manage_payments` | `settings.manage_payments` |
| `registration`, `triage`, `visits` | Arrival KYC rules, consultation gate, checkout | `settings.view` | `settings.update` |
| `ai` | Claude + Azure Speech keys for consultation notes | `settings.update` | `settings.update` |

By default `super_admin` and `hospital_admin` can do everything here. `accountant` can **view** billing.

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/settings` | Every group you may view (values only) |
| GET | `/api/v1/settings/{group}` | One group: values, form schema, `can_update` |
| PUT | `/api/v1/settings/{group}` | Partial update |
| POST | `/api/v1/settings/mpesa/test` | Check the M-Pesa credentials against Safaricom |
| POST | `/api/v1/settings/mpesa/rotate-callback-token` | Issue a new M-Pesa callback URL |

---

## All settings

### `hospital`
| Key | Type | Default | Notes |
|---|---|---|---|
| `name` | string ≤150 | `Guru Nanak Hospital` | Shown on the public booking page |
| `phone` | string | null | |
| `email` | email | null | |
| `address` | text ≤500 | null | |
| `public_booking_url` | url | null | The React booking page link, used in patient messages |

### `appointments`
| Key | Type | Default | Meaning |
|---|---|---|---|
| `public_booking_enabled` | bool | `true` | When off, every `/public/*` endpoint returns 503 |
| `require_approval_public` | bool | `true` | Public and patient-app bookings start as `pending` until staff approve them |
| `require_approval_staff` | bool | `false` | Staff bookings are confirmed straight away unless this is on |
| `require_approval_on_patient_reschedule` | bool | `true` | A patient reschedule sends the booking back to `pending` |
| `min_lead_minutes` | int 0–10080 | `60` | Slots sooner than this aren't offered to patients |
| `max_days_ahead` | int 1–365 | `30` | How far ahead patients can book |
| `allow_patient_cancel` | bool | `true` | |
| `cancel_cutoff_hours` | int 0–168 | `2` | Patients can't cancel or reschedule this close to the start |
| `allow_patient_reschedule` | bool | `true` | |
| `max_reschedules` | int 0–10 | `2` | Per appointment, by the patient |
| `max_active_bookings_per_phone` | int 1–20 | `3` | Anti-abuse limit on public bookings |
| `default_slot_minutes` | int 5–240 | `30` | Used when a schedule doesn't set its own slot length |

### `billing`
| Key | Type | Default | Meaning |
|---|---|---|---|
| `appointment_fees_enabled` | bool | `false` | Master switch. When off, every appointment is free (`payment_status: not_required`) |
| `payment_timing` | enum | `at_booking` | `at_booking`: an STK push goes out immediately and the slot is held until paid. `on_approval`: the STK push goes out when staff approve. `at_reception`: staff collect payment at check-in |
| `payment_window_minutes` | int 2–1440 | `15` | An unpaid `at_booking` reservation expires after this |
| `default_fee` | decimal | `0` | Used when no pricing rule matches (see appointments pricing) |
| `currency` | enum | `KES` | |
| `allow_waivers` | bool | `true` | Authorised staff can waive a fee, with a reason |

### `mpesa`
| Key | Type | Default | Notes |
|---|---|---|---|
| `enabled` | bool | `false` | |
| `environment` | enum | `sandbox` | `sandbox` or `production` |
| `consumer_key` 🔒 | string | — | From the Daraja app |
| `consumer_secret` 🔒 | string | — | |
| `passkey` 🔒 | string | — | Lipa na M-Pesa Online passkey |
| `shortcode` | string | — | Paybill, or the store number for a till |
| `transaction_type` | enum | `CustomerPayBillOnline` | Or `CustomerBuyGoodsOnline` |
| `party_b` | string | — | Till number for buy goods. Defaults to the shortcode |
| `account_reference_prefix` | string ≤6 | `GNH` | Shown on the customer's M-Pesa prompt |
| `callback_url` | read-only | computed | Paste this into the Daraja portal if asked |

### `ai`
| Key | Type | Default | Notes |
|---|---|---|---|
| `notes_enabled` | bool | `false` | Master switch for mic streaming and Claude drafts ([consultations.md](consultations.md)) |
| `anthropic_api_key` 🔒 | string | — | From console.anthropic.com |
| `claude_model` | enum | `claude-opus-5-5` | `claude-opus-5-5` (best quality) \| `claude-sonnet-5-5` \| `claude-haiku-5-5` |
| `azure_speech_key` 🔒 | string | — | Azure AI Speech resource key |
| `azure_speech_region` | string | `southafricanorth` | Region of the Speech resource |
| `default_language` | enum | `en-KE` | or `sw-KE` |

Test the connections with `POST /api/v1/settings/ai/test-claude` (`"Connected to Claude successfully."`) and `POST /api/v1/settings/ai/test-speech`. Failures return a readable 422 or 503, e.g. `"Anthropic rejected the API key. Check it in Settings › AI."`.

🔒 **Secrets** are encrypted in the database and are **never returned**. Reads show:

```json
"consumer_key": { "has_value": true, "preview": "••••7890" }
```

To keep a secret, leave it out of the PUT. To replace it, send the new value. To clear it, send `null`.

---

## GET `/api/v1/settings`

```bash
curl https://nanak-api.techlup.co.ke/api/v1/settings \
  -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
```

```json
{
  "success": true,
  "message": "OK",
  "data": {
    "billing": {
      "label": "Appointment charges",
      "can_update": false,
      "values": { "appointment_fees_enabled": false, "payment_timing": "at_booking", "...": "..." }
    }
  },
  "meta": {},
  "errors": null
}
```

## GET `/api/v1/settings/{group}`

Also returns a `schema`, so the React settings screen can render the form without hard-coding the fields:

```json
{
  "data": {
    "group": "billing",
    "label": "Appointment charges",
    "can_update": true,
    "values": { "appointment_fees_enabled": false, "payment_timing": "at_booking", "payment_window_minutes": 15, "default_fee": 0, "currency": "KES", "allow_waivers": true },
    "schema": {
      "appointment_fees_enabled": { "type": "bool", "label": "Charge for appointments", "secret": false, "default": false },
      "payment_timing": {
        "type": "enum",
        "label": "When patients pay",
        "options": { "at_booking": "At booking (STK push immediately, slot held until paid)", "on_approval": "When the appointment is approved", "at_reception": "At reception on arrival" },
        "secret": false,
        "default": "at_booking"
      },
      "payment_window_minutes": { "type": "int", "label": "...", "min": 2, "max": 1440, "secret": false, "default": 15 }
    }
  }
}
```

Errors: `403` if you lack the group's view permission, `404` for an unknown group.

## PUT `/api/v1/settings/{group}`

Send only the keys you want to change.

```bash
curl -X PUT https://nanak-api.techlup.co.ke/api/v1/settings/billing \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"appointment_fees_enabled":true,"payment_timing":"at_booking","default_fee":1000}'
```

**200** returns the same shape as GET, with `message: "Settings saved."`, or `"No changes."` when nothing changed. Every save writes a `settings_changed` [audit log](audit-logs.md) entry listing the changed keys, with old and new values. Secrets appear there as `[redacted]`.

| Status | Example |
|---|---|
| 403 | Missing the group's update permission |
| 422 | `errors.free_money: ["This setting does not exist."]` |
| 422 | `errors.callback_token: ["This setting is read-only."]` |
| 422 | `errors.payment_timing: ["The selected payment timing is invalid."]` |
| 422 | `errors.max_days_ahead` when sending `null` for a setting that has a default |

## POST `/api/v1/settings/mpesa/test`

Requests a Daraja OAuth token using the saved key and secret for the selected environment. Use it as a "Test connection" button after pasting credentials.

**200:** `{"environment": "sandbox", "connected": true}` with `message: "Connected to Safaricom Daraja successfully."`

**422 messages:**
- `M-Pesa consumer key and secret are not set.`
- `Safaricom rejected the consumer key/secret for the selected environment.`
- `Could not reach Safaricom Daraja. Check the server internet connection.`

## POST `/api/v1/settings/mpesa/rotate-callback-token`

Generates a new secret callback URL (`data.callback_url`). The old URL stops working **immediately**, so rotate only if you think it leaked. The callback URL is sent with every STK push, so you don't need to update anything in Daraja.

## `lab` group

| Key | Type | Default | Meaning |
|---|---|---|---|
| `require_wristband_scan_for_collection` | bool | `false` | Lab must scan the patient's wristband (QR/RFID) in `POST /lab-orders/{id}/collect` (`scan_value`). See [lab.md](lab.md#verify-the-patient-at-the-lab-scan). |

## AI phone agent token

`GET | POST | DELETE /api/v1/settings/ai-agent/token` generates, rotates and revokes the token the AI phone agent uses to book appointments. See [ai-agent.md](ai-agent.md).

## `pharmacy` group

| Key | Type | Default | Meaning |
|---|---|---|---|
| `billing_enabled` | bool | `false` | Bill patients for drugs dispensed |
| `payment_timing` | enum | `before_dispense` | `before_dispense` (pay before hand-over) or `at_checkout` (added to the visit bill, paid before checkout) |
| `block_checkout_with_balance` | bool | `true` | With billing on, block visit checkout while the bill has a balance |

Updating requires `settings.manage_payments`. See [pharmacy.md](pharmacy.md) and [billing.md](billing.md).
