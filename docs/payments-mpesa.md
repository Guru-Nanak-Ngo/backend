# Appointment Fees, Payments & M-Pesa

Charging for appointments is **off by default**. An administrator turns it on and configures it:

1. **Switch fees on** and choose **when patients pay**, under the `billing` settings ([settings.md](settings.md)).
2. **Set prices** with flexible pricing rules (below).
3. **Paste M-Pesa Daraja credentials** in the `mpesa` settings, so patients get an **STK push** (the "Enter M-Pesa PIN" prompt on their phone). See [M-Pesa STK push](#m-pesa-stk-push).

## Payment timing (`billing.payment_timing`)

| Value | What happens |
|---|---|
| `at_booking` | Public and patient-app bookings start as **`pending_payment`**. An STK push is sent immediately and the slot is held for `payment_window_minutes` (default 15). Paid → the booking moves on to `pending` or `approved` (per approval settings). Not paid in time → `expired` and the slot is freed. Staff bookings aren't held: their fee is collected at the desk |
| `on_approval` | The booking goes through approval as normal. When staff approve it, an STK push is sent to the patient |
| `at_reception` | Nothing is requested in advance. Reception collects at arrival (STK push or cash) |

In every mode, **check-in is blocked until the fee is paid or waived**: `"The appointment fee must be paid or waived before check-in."`.

Each appointment carries a fee snapshot. **Changing a price later never changes existing appointments.**

```json
"fee": { "amount": 1200, "currency": "KES", "payment_status": "unpaid", "payment_due_at": "2026-11-29T12:15:00+03:00" }
```

| `payment_status` | Meaning |
|---|---|
| `not_required` | Free (fees off, or price 0) |
| `unpaid` | A fee is due and nothing has been requested yet, or the last request failed |
| `pending` | An STK push was sent and we're waiting for the customer |
| `paid` | Paid (M-Pesa or cash) |
| `waived` | Waived by authorised staff, with a reason |
| `failed` | The last attempt failed. You can retry |

---

## Pricing rules

A rule can target a **department**, a **practitioner**, a **visit type**, or any combination. Empty fields mean "any". **The most specific active rule wins:**

| Rank | Rule matches | Example |
|---|---|---|
| 1 | practitioner + visit type | Dr. Kaur, review: KES 1,500 |
| 2 | practitioner | Dr. Kaur (specialist): KES 2,500 |
| 3 | department + visit type | Dental follow-up: KES 800 |
| 4 | department | Dental: KES 1,000 |
| 5 | visit type | Any follow-up: KES 600 |
| 6 | no rule | `billing.default_fee` |

"Any doctor" bookings are priced at **department level** (ranks 3–6), so the price a patient is quoted can't change once a doctor is assigned. A rule with amount `0` makes that combination free.

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/appointment-fees` | `billing.view` (admins, accountant, receptionist) |
| POST | `/api/v1/appointment-fees` | `settings.manage_payments` |
| PUT | `/api/v1/appointment-fees/{id}` | `settings.manage_payments` |
| DELETE | `/api/v1/appointment-fees/{id}` | `settings.manage_payments` |
| GET | `/api/v1/appointment-fees/quote` | `appointments.create` or `billing.view` |
| GET | `/api/v1/public/fees/quote` | public |

### POST `/api/v1/appointment-fees`

| Field | Rules |
|---|---|
| `label` | required ≤100, shown to patients, e.g. "Specialist consultation" |
| `department` | optional slug |
| `practitioner` | optional ULID. Must belong to `department` if both are given |
| `visit_type` | optional `new` \| `follow_up` \| `review` |
| `amount` | required, 0–1,000,000, 2 decimals |
| `is_active` | bool (default true) |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/appointment-fees \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"label":"Dental consultation","department":"dental","amount":1500}'
```

```json
{ "data": { "id": "01jf...", "label": "Dental consultation", "department": { "slug": "dental", "name": "Dental Clinic" }, "practitioner": null, "visit_type": null, "amount": 1500, "is_active": true, "specificity": 2, "updated_at": "..." } }
```

Only one *active* rule can exist per combination. A second one returns **422** `errors.amount: ["An active price already exists for this combination. Edit that rule instead."]`. PUT takes the same body as POST.

### GET `/appointment-fees/quote` and `/public/fees/quote`

Query: `department` (required slug), `practitioner?`, `visit_type?` (default `new`).

```json
{ "data": { "required": true, "amount": 1500, "currency": "KES", "label": "Dental consultation" } }
```

While fees are off it returns `{"required": false, "amount": 0, "currency": "KES", "label": "Free"}`. The public booking page should show this price before the patient confirms.

---

## M-Pesa STK push

_Coming in the next section of this document: credentials, callback, staff payment collection and the public payment flow._
