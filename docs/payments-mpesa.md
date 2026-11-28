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

### 1. Set up Daraja

1. Create an app on [developer.safaricom.co.ke](https://developer.safaricom.co.ke) with **Lipa na M-Pesa Online**.
2. **Sandbox (testing):**
   - Use your app's Consumer Key and Secret.
   - Shortcode `174379`, passkey from the Daraja simulator page.
   - Use a test phone number from the Daraja sandbox.
3. **Production:** after go-live, Safaricom emails your production passkey. Use the live app's key and secret and your paybill or till number.
4. Save the credentials. Secrets are encrypted and never shown again:

```bash
curl -X PUT https://nanak-api.techlup.co.ke/api/v1/settings/mpesa \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"enabled":true,"environment":"sandbox","consumer_key":"...","consumer_secret":"...","passkey":"...","shortcode":"174379","transaction_type":"CustomerPayBillOnline"}'
```

5. Click **Test connection** (`POST /api/v1/settings/mpesa/test`) to confirm Safaricom accepts the key and secret.
6. Turn on fees: `PUT /settings/billing {"appointment_fees_enabled": true, "payment_timing": "at_booking"}`, then add pricing rules.

For a **till** (Buy Goods), set `"transaction_type":"CustomerBuyGoodsOnline"`, set `shortcode` to the store number and `party_b` to the till number.

### 2. Callback URL

Every STK push tells Safaricom to post the result to:

```
https://nanak-api.techlup.co.ke/api/v1/payments/mpesa/callback/{secret-token}
```

The full URL is shown as `callback_url` in `GET /settings/mpesa`.
- The token is random and can be rotated (`POST /settings/mpesa/rotate-callback-token`). A wrong token gets 404.
- Repeated callbacks are ignored, and Safaricom always gets `{"ResultCode":0,"ResultDesc":"Accepted"}`.
- The server must be reachable over **HTTPS from the internet**, so localhost callbacks won't arrive.
- If a callback is lost, the system asks Daraja directly: automatically when the patient page polls `payment-status`, or when staff press **Check status** (`POST /payments/{id}/query`).

### 3. What patients see

What's shown on the prompt:
- **Account reference:** `account_reference_prefix` + booking code, e.g. `GNH7K3QX9`
- **Amount:** the fee rounded up to whole shillings

| Daraja result | Payment status | Effect |
|---|---|---|
| `0` | `success` | The receipt (e.g. `TKR1ABC2DE`) is stored, the fee becomes `paid`, and a pay-at-booking reservation moves to `pending`/`approved` |
| `1032` | `cancelled` | The patient pressed cancel. The fee becomes `failed`, and they can retry |
| `1037` | `timeout` | The phone couldn't be reached. They can retry |
| other | `failed` | e.g. insufficient balance. They can retry |

- The same appointment can't be prompted twice within **60 seconds** (409 `"A payment request was just sent. Please check your phone or try again in a minute."`).
- A pay-at-booking reservation isn't expired while a prompt sent in the last **2 minutes** is still pending, so the patient has time to enter their PIN.
- If money arrives after a reservation expired, it is still recorded. The timeline then says *"Payment received after the reservation expired. Please contact the patient to rebook or refund."*

---

## Public page payment flow

When the patient books with fees on and `at_booking` timing:

1. `POST /public/appointments` returns `status: pending_payment`, `fee.payment_status: pending` and `fee.payment_due_at`. The STK push has already been sent. Show "Check your phone, enter your M-Pesa PIN" with a countdown to `payment_due_at`.
2. Poll **GET `/public/appointments/{reference}/payment-status`** 🔑 every 3–5 seconds:

```json
{
  "data": {
    "appointment": { "reference": "APT-7K3QX9", "status": { "value": "pending", "label": "Awaiting approval" }, "fee": { "amount": 1500, "currency": "KES", "payment_status": "paid", "payment_due_at": null }, "...": "..." },
    "payment": { "method": "mpesa", "status": "success", "message": "The service request is processed successfully.", "receipt": "TKR1ABC2DE", "phone": "2547•••••678", "requested_at": "2026-11-29T12:00:05+03:00" }
  }
}
```

   - `payment.status = success`: show "Paid, receipt TKR1ABC2DE".
   - `cancelled`, `timeout` or `failed`: show `payment.message` and a **Try again** button.
   - `appointment.status = expired`: the slot was released, so offer to book again.

3. **Try again / pay with another number:** **POST `/public/appointments/{reference}/pay`** 🔑 with body `{"phone": "0799888777"}` (optional). **200:** `"Check your phone and enter your M-Pesa PIN to complete the payment."` with the same `{appointment, payment}` shape.

For `on_approval`, the prompt arrives when the hospital approves the booking. Use the same `payment-status` and `pay` endpoints.

---

## Staff: collecting payments

| Method | Path | Permission | Body |
|---|---|---|---|
| POST | `/api/v1/appointments/{id}/payments/mpesa` | `payments.collect` | `phone?`. STK push to the patient's phone or another number |
| POST | `/api/v1/appointments/{id}/payments/cash` | `payments.collect` | `reference?` (receipt book no.) |
| POST | `/api/v1/appointments/{id}/payments/waive` | `payments.waive` | `reason` **required** (only if `billing.allow_waivers`) |
| GET | `/api/v1/payments` | `payments.view` | ledger |
| GET | `/api/v1/payments/{id}` | `payments.view` | |
| POST | `/api/v1/payments/{id}/query` | `payments.collect` | "Check status" for a pending STK push |

Defaults:
- **Receptionist:** view, collect
- **Accountant:** view, collect, waive
- **Hospital admin:** all

The appointment's `allowed_actions` include `collect_payment` and `waive_fee` while a fee is outstanding. `GET /appointments/{id}` includes the appointment's `payments` history.

All three collection endpoints return `{ "payment": {...}, "appointment": {...} }`. Messages: `"M-Pesa prompt sent to the patient's phone."`, `"Cash payment recorded."`, `"Fee waived."`.

| Status | Message |
|---|---|
| 422 | `This appointment has no outstanding fee.` |
| 422 | `M-Pesa payments are not enabled.` / `M-Pesa is not fully configured. Missing: passkey.` |
| 422 | Daraja's own error, e.g. `Bad Request - Invalid PhoneNumber` |
| 422 | `Fee waivers are disabled in the billing settings.` |
| 409 | `A payment request was just sent. Please check your phone or try again in a minute.` |

### Payment object

```json
{
  "id": "01jg...",
  "method": "mpesa",
  "status": "success",
  "amount": 1500,
  "currency": "KES",
  "phone": "254712345678",
  "mpesa_receipt": "TKR1ABC2DE",
  "reference": null,
  "result_code": "0",
  "result_desc": "The service request is processed successfully.",
  "environment": "sandbox",
  "initiated_by": { "name": "Front Desk" },
  "appointment": { "id": "01je...", "reference": "APT-7K3QX9", "start_at": "2026-11-30T09:00:00+03:00" },
  "patient": { "id": "01jd...", "patient_no": "GNH-000123", "full_name": "Amina Odhiambo" },
  "paid_at": "2026-11-29T12:00:41+03:00",
  "created_at": "2026-11-29T12:00:05+03:00"
}
```

`method` is `mpesa`, `cash` or `waiver`. `status` is `pending`, `success`, `failed`, `cancelled` or `timeout`.

### GET `/api/v1/payments`

Filters: `status`, `method`, `from`/`to` (dates), `q` (M-Pesa receipt, phone or booking reference), `per_page`.

`meta.totals.collected` is the sum of successful M-Pesa and cash payments in the date range. Waivers aren't counted.

## Go-live checklist

- [ ] Production Daraja app approved, and the production passkey received
- [ ] `environment: production` with the live key, secret, passkey and shortcode, and **Test connection** passes
- [ ] `APP_URL=https://nanak-api.techlup.co.ke` is set on the server, so the callback URL is correct
- [ ] A KES 1 test payment to your own phone is confirmed in the `/payments` ledger
- [ ] Pricing rules reviewed, then `billing.appointment_fees_enabled: true`
