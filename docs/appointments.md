# Appointments

Professional appointment workflow for staff (React admin / reception), the patient app, and the public booking page (see [public-booking.md](public-booking.md)). Every action is a separate endpoint with its own permission. Each one writes a **timeline entry** on the appointment, an **audit log** entry, and (if the patient has an email) a **notification**.

- Slots come from doctor schedules ([departments-schedules.md](departments-schedules.md)).
- Booking rules come from the `appointments` settings ([settings.md](settings.md)).
- Fees and M-Pesa are covered in [payments-mpesa.md](payments-mpesa.md).

## Lifecycle

```mermaid
stateDiagram-v2
    [*] --> pending_payment: booked (fees on, pay at booking)
    [*] --> pending: booked (needs approval)
    [*] --> approved: booked (auto-confirmed)
    pending_payment --> pending: paid
    pending_payment --> approved: paid (no approval needed)
    pending_payment --> expired: payment window passed
    pending_payment --> cancelled
    pending --> approved: approve
    pending --> rejected: reject
    pending --> cancelled: cancel
    approved --> pending: patient reschedule (re-approval on)
    approved --> checked_in: check-in (on the day)
    approved --> no_show: no-show (after start time)
    approved --> cancelled: cancel
    checked_in --> in_progress: start
    checked_in --> cancelled: cancel (patient left)
    in_progress --> completed: complete
```

| Status | Label (`status.label`) | Holds the slot? |
|---|---|---|
| `pending_payment` | Awaiting payment | yes, until `payment_due_at` |
| `pending` | Awaiting approval | yes |
| `approved` | Confirmed | yes |
| `checked_in` | Checked in | yes |
| `in_progress` | In consultation | yes |
| `completed` | Completed | — |
| `cancelled` | Cancelled | no |
| `rejected` | Declined | no |
| `no_show` | Did not attend | — |
| `expired` | Expired (unpaid) | no |

**Initial status when booked:**
- **Staff and walk-in bookings** start `approved`, or `pending` if the `require_approval_staff` setting is on.
- **Public and patient-app bookings** start `pending`, or `approved` if `require_approval_public` is off.
- With fees on and "pay at booking", any booking starts at `pending_payment` instead.

**Double booking is impossible.** Booking and rescheduling lock the practitioner, then re-check capacity. They also refuse to give a patient two overlapping appointments. Both cases return **409**.

**"Any doctor":** book with `department` and no `practitioner`. The system assigns the least busy practitioner who is free at that time.

## Who can do what (defaults)

| Action | Endpoint | Permission | Roles |
|---|---|---|---|
| List / view | `GET /appointments`, `GET /appointments/{id}` | `appointments.view` | all staff |
| Book | `POST /appointments` | `appointments.create` | admin, doctor, receptionist |
| Edit notes / visit type | `PATCH /appointments/{id}` | `appointments.update` | admin, doctor, receptionist |
| Approve / reject | `POST …/approve`, `…/reject` | `appointments.approve` | admin, receptionist |
| Reschedule | `POST …/reschedule` | `appointments.reschedule` | admin, doctor, receptionist |
| Check in | `POST …/check-in` | `appointments.check_in` | admin, receptionist, nurse |
| Start consultation | `POST …/start` | `appointments.start` | admin, doctor |
| Complete | `POST …/complete` | `appointments.complete` | admin, doctor |
| No-show | `POST …/no-show` | `appointments.mark_no_show` | admin, doctor, receptionist |
| Cancel | `POST …/cancel` | `appointments.cancel` | admin, receptionist |
| Patient app | `/me/appointments…` | `appointments.*_own` | patient |

Each appointment returns **`allowed_actions`**, the buttons this user can use right now given their permissions and the current status, e.g. `["approve","reject","reschedule","cancel"]`. Render buttons from it. The server still checks every action.

---

## Appointment object

```json
{
  "id": "01je0...",
  "reference": "APT-7K3QX9",
  "status": { "value": "approved", "label": "Confirmed" },
  "start_at": "2026-11-30T09:00:00+03:00",
  "end_at": "2026-11-30T09:30:00+03:00",
  "visit_type": { "value": "follow_up", "label": "Follow-up" },
  "reason": "BP review",
  "staff_notes": "Bring previous lab results",
  "channel": "staff",
  "queue_number": null,
  "patient": { "id": "01jdx...", "patient_no": "GNH-000123", "full_name": "Wanjiku Kamau", "phone": "254712345678", "gender": "female", "age": 36 },
  "department": { "slug": "general-opd", "name": "General OPD" },
  "practitioner": { "id": "01jdy...", "name": "Dr. Asha Kaur" },
  "fee": { "amount": 0, "currency": "KES", "payment_status": "not_required", "payment_due_at": null },
  "reschedule_count": 0,
  "approved_at": "2026-11-29T12:00:00+03:00",
  "cancelled_at": null, "cancellation_reason": null, "rejection_reason": null,
  "checked_in_at": null, "started_at": null, "completed_at": null,
  "allowed_actions": ["reschedule", "cancel"],
  "timeline": [
    { "event": "booked", "from": null, "to": "approved", "actor": { "name": "Front Desk" }, "actor_type": "staff", "reason": null, "meta": { "channel": "staff", "start_at": "2026-11-30T09:00:00+03:00" }, "at": "2026-11-29T12:00:00+03:00" }
  ],
  "created_at": "2026-11-29T12:00:00+03:00"
}
```

- `timeline` is included on `GET /appointments/{id}` and on action responses.
- `staff_notes` is never shown to patients.
- `channel` is one of `staff`, `walk_in`, `public_web` or `patient_app`.
- `visit_type` is one of `new`, `follow_up` or `review`.

Timeline `event` values are `booked`, `approved`, `rejected`, `cancelled`, `rescheduled` (meta: `from_start`, `to_start`, `from_practitioner`, `to_practitioner`), `checked_in` (meta: `queue_number`), `started`, `completed`, `no_show`, `expired`, and the payment events `payment_requested`, `payment_received`, `payment_failed`, `payment_waived`. `actor_type` is `staff`, `patient` or `system`.

---

## GET `/api/v1/appointments`

| Query | Description |
|---|---|
| `status` | One or more, comma separated: `pending,approved` |
| `date` | A single day `YYYY-MM-DD` |
| `from`, `to` | Date range |
| `department` | Slug |
| `practitioner` | Practitioner ULID |
| `patient` | Patient ULID |
| `channel` | `staff` \| `walk_in` \| `public_web` \| `patient_app` |
| `payment_status` | e.g. `unpaid` |
| `q` | Booking reference (`APT-7K3QX9`, `apt7k3qx9`), patient name, phone or patient number |
| `mine=1` | Only the signed-in doctor's own appointments |
| `direction` | Sort by `start_at`: `asc` (default) \| `desc` |
| `per_page` | max 100 (default 25) |

```bash
# Approval queue
curl "https://nanak-api.techlup.co.ke/api/v1/appointments?status=pending&from=2026-11-30" \
  -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
```

## POST `/api/v1/appointments` (staff booking)

| Field | Rules |
|---|---|
| `patient_id` | Existing patient ULID, **or** |
| `patient` | An object to register a new patient (same fields as [POST /patients](patients.md)). If the first name, phone and DOB match an existing patient, that record is reused |
| `practitioner` | Practitioner ULID, **or** |
| `department` | Department slug ("any doctor") |
| `start_at` | required. Exact slot start from `/availability`, ISO-8601. Any timezone is accepted and converted to Nairobi |
| `visit_type` | `new` (default) \| `follow_up` \| `review` |
| `reason` | ≤1000, shown to the patient |
| `staff_notes` | ≤5000, internal |
| `walk_in` | bool. Sets channel `walk_in` |

Channel is `staff` by default, `walk_in` with `walk_in: true`, and `ai_agent` when the AI phone agent's token books (see [ai-agent.md](ai-agent.md)).

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/appointments \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"patient_id":"01jdx...","practitioner":"01jdy...","start_at":"2026-11-30T09:00:00+03:00","visit_type":"follow_up","reason":"BP review"}'

# New walk-in patient, any doctor in General OPD
-d '{"patient":{"first_name":"Juma","last_name":"Hassan","phone":"0722111222","date_of_birth":"1985-02-01"},"department":"general-opd","start_at":"2026-11-30T08:00:00+03:00","walk_in":true}'
```

**201:** `"Appointment booked."` with the appointment object.

| Status | Message |
|---|---|
| 409 | `This time slot is no longer available. Please choose another time.` |
| 409 | `The patient already has an appointment at this time.` |
| 422 | `The practitioner does not work in this department.` / validation errors |

## GET `/api/v1/appointments/{id}`

The full object with `timeline`.

## PATCH `/api/v1/appointments/{id}`

Only `visit_type`, `reason` and `staff_notes` can change here. Use the action endpoints for time and status.

---

## Actions: `POST /api/v1/appointments/{id}/{action}`

Every action returns the updated appointment (with `timeline`) and a message. A disallowed transition returns **422**, e.g. `"Cannot cancel an appointment that is completed."`.

| Action | Body | Rules | Success message |
|---|---|---|---|
| `approve` | `note?` | Only `pending` (`"Only appointments awaiting approval can be approved."`). With fees "on approval", this also requests payment | `Appointment approved.` |
| `reject` | `reason` **required** | `pending` | `Appointment declined.` |
| `cancel` | `reason` **required** | pending_payment / pending / approved / checked_in | `Appointment cancelled.` |
| `reschedule` | `start_at` required (future), `practitioner?`, `reason?` | Upcoming only. The new slot must be open (409), and a different time (`"Choose a different time to reschedule."`). Staff reschedules keep the status | `Appointment rescheduled.` |
| `check-in` | — | The patient must be **registered** ([registration.md](registration.md)). `approved` **on the appointment day** (`"Check-in is only possible on the day of the appointment."`). The fee must be settled (`"The appointment fee must be paid or waived before check-in."`). Assigns the practitioner's next **queue number** for that day | `Checked in. Queue number 3.` |
| `start` | — | Opens the consultation session ([consultations.md](consultations.md)). `checked_in`, and the patient must be **triaged** (`"The patient has not been triaged yet. A nurse must record vitals and set the priority first."`, see [triage.md](triage.md)) | `Consultation started.` |
| `complete` | `note?` | `in_progress` | `Appointment completed.` |
| `no-show` | `note?` | `approved` and the start time has passed (`"Cannot mark as no-show before the appointment time."`) | `Marked as no-show.` |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/appointments/01je0.../reject \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"reason":"Doctor unavailable, please choose another day"}'
```

---

## Dashboards

### GET `/api/v1/appointments/board?date=2026-11-30&department=general-opd`

The reception and clinic board for one day, grouped by practitioner, with the live queue. Expired and rejected bookings are left out.

```json
{
  "data": {
    "date": "2026-11-30",
    "totals": { "pending_payment": 0, "pending": 2, "approved": 9, "checked_in": 3, "in_progress": 1, "completed": 4, "cancelled": 1, "rejected": 0, "no_show": 0, "expired": 0 },
    "practitioners": [
      {
        "practitioner": { "id": "01jdy...", "name": "Dr. Asha Kaur" },
        "counts": { "approved": 3, "checked_in": 2, "...": 0 },
        "now_serving": { "id": "01je...", "reference": "APT-7K3QX9", "queue_number": 2, "patient": "Wanjiku Kamau", "start_at": "...", "checked_in_at": "..." },
        "queue": [ { "queue_number": 3, "patient": "Juma Hassan", "...": "..." } ],
        "appointments": [ { "...": "full appointment objects ordered by time" } ]
      }
    ]
  }
}
```

### GET `/api/v1/appointments/stats?from=2026-11-01&to=2026-11-30`

```json
{ "data": { "from": "2026-11-01", "to": "2026-11-30", "total": 412, "by_status": { "completed": 300, "no_show": 12, "...": 0 }, "by_channel": { "staff": 210, "public_web": 150, "patient_app": 40, "walk_in": 12 }, "awaiting_approval": 7 } }
```

`awaiting_approval` counts upcoming `pending` requests, which works well as a badge for the approval queue.

---

## Patient app: `/api/v1/me/appointments`

For signed-in users with the `patient` role whose account is linked to a patient record. Without a linked record these endpoints return **403** `"No patient record is linked to this account."`.

| Method | Path | Notes |
|---|---|---|
| GET | `/me/appointments?scope=upcoming\|past` | Own appointments, newest first |
| POST | `/me/appointments` | `department` or `practitioner`, `start_at`, `visit_type?`, `reason?`. Same rules as the public booking (notice, days ahead, online-bookable only, per-phone limit) |
| POST | `/me/appointments/{id}/cancel` | `reason?` |
| POST | `/me/appointments/{id}/reschedule` | `start_at`, `practitioner?` (same department) |

Patient limits (from settings) come back as **422** with a message you can show directly:
- `Online cancellation is disabled. Please call the hospital.`
- `Appointments cannot be cancelled online less than 2 hours before the start time. Please call the hospital.`
- `This appointment has already been rescheduled 2 times. Please call the hospital.`
- `You already have 3 upcoming appointments. Please attend or cancel one before booking another.`
- `Please book a new appointment to see another department.`

When `require_approval_on_patient_reschedule` is on, a patient reschedule of a confirmed appointment goes back to `pending`.

---

## Notifications

When the patient has an email, they receive a message on: booked, approved, declined, cancelled, rescheduled, expired and payment received. Mail uses `MAIL_MAILER`, which is `log` for now. The `App\Listeners\SendAppointmentNotification` listener is where SMS will be added.

## Unpaid reservations

`pending_payment` bookings expire once `payment_due_at` passes. This happens automatically the next time appointments are listed or viewed, so no scheduler is needed. `php artisan appointments:expire-unpaid` does the same thing and can be scheduled later.
