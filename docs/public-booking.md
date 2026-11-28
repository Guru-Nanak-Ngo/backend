# Public Booking API (for the public React page)

Patients book **without an account**. They enter their details, choose a clinic and a time, and get a **booking reference** (e.g. `APT-7K3QX9`). They manage the booking later with **reference + phone number**.

- Base: `https://nanak-api.techlup.co.ke/api/v1/public`
- **No `Authorization` header.** Rate limited per IP: 60 requests/min overall, and 10/min for booking, lookup, cancel and reschedule.
- If the admin turns off `appointments.public_booking_enabled`, every endpoint except `booking-config` returns **503** `"Online booking is currently unavailable. Please call …"`.

| Step | Method | Path |
|---|---|---|
| 0 | GET | `/public/booking-config` |
| 1 | GET | `/public/departments` |
| 2 | GET | `/public/departments/{slug}/practitioners` (optional "choose a doctor") |
| 3 | GET | `/public/availability` |
| 4 | POST | `/public/appointments` |
| — | POST | `/public/appointments/lookup` ("Manage my booking") |
| — | GET | `/public/appointments/{reference}` 🔑 |
| — | POST | `/public/appointments/{reference}/cancel` 🔑 |
| — | POST | `/public/appointments/{reference}/reschedule` 🔑 |
| — | POST/GET | `/public/appointments/{reference}/pay`, `/payment-status` 🔑 (see [payments-mpesa.md](payments-mpesa.md)) |

🔑 Send the header `X-Booking-Token: <manage_token>`. You get the token from booking or lookup, and it is valid for **30 minutes**. When it expires these endpoints return **401** `"Your session has expired. Please look up your booking again."`.

---

## 0. GET `/public/booking-config`

Load this first. It works even when booking is closed, so the page can show a "closed" message.

```json
{
  "success": true,
  "data": {
    "hospital": { "name": "Guru Nanak Hospital", "phone": "+254 700 000 000", "email": "info@gurunanak.example", "address": "Nairobi" },
    "booking": { "enabled": true, "requires_approval": true, "min_lead_minutes": 60, "max_days_ahead": 30, "allow_cancel": true, "allow_reschedule": true, "cancel_cutoff_hours": 2, "max_reschedules": 2 },
    "payments": { "fees_enabled": false, "payment_timing": "at_booking", "payment_window_minutes": 15, "currency": "KES", "mpesa_enabled": false },
    "visit_types": [ { "value": "new", "label": "New consultation" }, { "value": "follow_up", "label": "Follow-up" }, { "value": "review", "label": "Review / results" } ],
    "timezone": "Africa/Nairobi"
  }
}
```

Suggested UI:
- If `booking.enabled` is false, show "Online booking unavailable, call {hospital.phone}".
- If `requires_approval` is true, tell the patient "We'll confirm your request".
- If `payments.fees_enabled` is true, show the price (from the fee quote in [payments-mpesa.md](payments-mpesa.md)) and, for `at_booking`, a note that "You'll receive an M-Pesa prompt".

## 1. GET `/public/departments`

Lists only public, active departments that have at least one practitioner taking online bookings.

```json
{ "data": [ { "slug": "dental", "name": "Dental Clinic", "description": "Check-ups, fillings, extractions" } ] }
```

## 2. GET `/public/departments/{slug}/practitioners`

```json
{ "data": [ { "id": "01jdy...", "name": "Dr. Asha Kaur", "title": "Dr.", "specialty": "Dentistry", "bio": "..." } ] }
```

Offer "Any available doctor" as the default choice. That means leaving `practitioner` out in the next steps.

## 3. GET `/public/availability`

| Query | Rules |
|---|---|
| `department` | required slug |
| `practitioner` | optional ULID |
| `date_from` | required `YYYY-MM-DD` |
| `date_to` | optional. Range ≤14 days |

```bash
curl "https://nanak-api.techlup.co.ke/api/v1/public/availability?department=dental&date_from=2026-11-30&date_to=2026-12-06" -H "Accept: application/json"
```

```json
{
  "data": {
    "timezone": "Africa/Nairobi",
    "days": [
      { "date": "2026-11-30", "slots": [
        { "start": "2026-11-30T08:30:00+03:00", "end": "2026-11-30T09:00:00+03:00", "remaining": 2 },
        { "start": "2026-11-30T09:00:00+03:00", "end": "2026-11-30T09:30:00+03:00", "remaining": 1 }
      ] }
    ]
  }
}
```

The results already apply the minimum notice and maximum days ahead. Doctor names are never exposed here. Days without free slots are left out, so render them as disabled in the calendar.

## 4. POST `/public/appointments`

| Field | Rules |
|---|---|
| `first_name`, `last_name` | required ≤80 |
| `other_names` | optional |
| `gender` | `male` \| `female` \| `other` |
| `date_of_birth` | **required** (used to recognise returning patients) |
| `phone` | **required** Kenyan mobile, e.g. `0712345678`. Also the M-Pesa number |
| `email` | optional. Booking updates are emailed to it |
| `department` | required slug |
| `practitioner` | optional ULID |
| `start_at` | required. `start` of the chosen slot |
| `visit_type` | `new` (default) \| `follow_up` \| `review` |
| `reason` | optional ≤1000 |
| `consent` | **must be true** (terms / privacy checkbox) |
| `website` | **honeypot.** Put it in a hidden input and leave it empty. Bots fill it in and get 422 |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/public/appointments \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"first_name":"Amina","last_name":"Odhiambo","date_of_birth":"1994-07-21","phone":"0712345678","email":"amina@example.com","department":"dental","start_at":"2026-11-30T09:00:00+03:00","reason":"Toothache","consent":true}'
```

**201 Created**

```json
{
  "success": true,
  "message": "Your appointment request has been received.",
  "data": {
    "appointment": {
      "reference": "APT-7K3QX9",
      "status": { "value": "pending", "label": "Awaiting approval" },
      "start_at": "2026-11-30T09:00:00+03:00",
      "end_at": "2026-11-30T09:30:00+03:00",
      "visit_type": { "value": "new", "label": "New consultation" },
      "reason": "Toothache",
      "department": "Dental Clinic",
      "practitioner": "Dr. Asha Kaur",
      "patient": { "first_name": "Amina", "phone": "2547•••••678" },
      "fee": { "amount": 0, "currency": "KES", "payment_status": "not_required", "payment_due_at": null },
      "rejection_reason": null,
      "cancellation_reason": null,
      "can_cancel": true,
      "can_reschedule": true,
      "created_at": "2026-11-29T12:00:00+03:00"
    },
    "manage_token": "eyJpdiI6...",
    "manage_token_expires_at": "2026-11-29T12:30:00+03:00"
  }
}
```

When approval is off, `message` is `"Your appointment is confirmed."` and the status is `approved`. **Show the reference prominently** and tell the patient to keep it. A returning patient (same first name, phone and DOB) is matched to their existing hospital record rather than duplicated.

| Status | Message / field |
|---|---|
| 409 | `This time slot is no longer available. Please choose another time.` Refresh availability |
| 409 | `The patient already has an appointment at this time.` |
| 422 | `You already have 3 upcoming appointments. Please attend or cancel one before booking another.` |
| 422 | `This practitioner does not accept online bookings.` / `This department does not accept online bookings.` |
| 422 | `errors.consent: ["Please accept the terms to book an appointment."]` |
| 422 | `errors.phone: ["The phone must be a valid Kenyan mobile number, e.g. 0712345678."]` |
| 429 | Too many attempts from this network |

---

## Manage my booking

### POST `/public/appointments/lookup`

```bash
-d '{"reference":"APT-7K3QX9","phone":"0712345678"}'
```

The reference format is forgiving: `apt7k3qx9` and `APT 7K3QX9` both work, and the phone can be in any Kenyan format. **200** returns the same `{ appointment, manage_token, manage_token_expires_at }`. A wrong reference or phone returns **404** `"We could not find a booking with those details."`. It's the same message for both, so the API doesn't reveal which bookings exist.

### GET `/public/appointments/{reference}` 🔑
Current state of the booking. Use it to refresh the page and to poll after an approval or payment.

### POST `/public/appointments/{reference}/cancel` 🔑
Body: `reason?`. **200:** `"Your appointment has been cancelled."`

### POST `/public/appointments/{reference}/reschedule` 🔑
Body: `start_at` (from availability for the same department) and an optional `practitioner`. **200:** `"Your appointment has been rescheduled."` If re-approval is on, the booking goes back to `pending`.

Show the cancel and reschedule buttons only when `can_cancel` / `can_reschedule` are true. If the patient is inside the cutoff or has hit the reschedule limit, they get a **422** whose message you can show as-is, e.g. `"Appointments cannot be cancelled online less than 2 hours before the start time. Please call the hospital."`.

## Paying (when fees are on)

See [payments-mpesa.md › Public page payment flow](payments-mpesa.md#public-page-payment-flow) for the STK push, polling `payment-status`, and retrying with `pay`.

## Status messages for the patient

| `status.value` | Suggested text |
|---|---|
| `pending_payment` | "Complete the M-Pesa payment to secure your slot" |
| `pending` | "Request received, we'll confirm shortly" |
| `approved` | "Confirmed, please arrive 15 minutes early" |
| `rejected` | "We couldn't confirm this request" + `rejection_reason` |
| `cancelled` | "Cancelled" |
| `expired` | "Reservation expired (payment not received)" |
| `checked_in` / `in_progress` / `completed` / `no_show` | as labelled |
