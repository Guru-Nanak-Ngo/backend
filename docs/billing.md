# Billing: Visit Bills & Payments

Each **visit** has at most **one bill**. Departments add **lines** to it: the pharmacy today, and lab and consultation charges later. The patient pays the **balance** by M-Pesa (STK push), cash, or an authorised **waiver**. Appointment fees are separate (see [appointments.md](appointments.md)), but both kinds of payment appear in the same payments ledger (`GET /payments`).

Rules:
- A payment always settles the **whole balance** at the moment it's requested. The lines it covered are then marked `paid: true` and **frozen**.
- New charges after a payment **reopen** the bill for just the new amount.
- While an M-Pesa prompt is waiting (up to 5 minutes), the bill can't be changed or paid another way. That returns **409** `"An M-Pesa payment for this bill is in progress. Wait for it to complete before changing the bill."`.
- With pharmacy billing on and `pharmacy.block_checkout_with_balance` set, `POST /visits/{id}/checkout` returns **422** `"This visit has an unpaid bill of KES 1,250. Collect payment or waive it before checkout."`.

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/bills?status=open&q=` | `billing.view` |
| GET | `/api/v1/bills/{id}` | `billing.view` |
| GET | `/api/v1/visits/{id}/bill` | `billing.view` (404 `"This visit has no charges yet."`) |
| POST | `/api/v1/bills/{id}/payments/mpesa` `{phone?}` | `payments.collect` |
| POST | `/api/v1/bills/{id}/payments/cash` `{reference?}` | `payments.collect` |
| POST | `/api/v1/bills/{id}/payments/waive` `{reason}` | `payments.waive` (and `billing.allow_waivers` must be on) |
| GET | `/api/v1/me/bills` | `billing.view_own` (patient app) |

## Bill object

```json
{
  "id": "01jx...",
  "bill_no": "BILL-000042",
  "status": "open",
  "currency": "KES",
  "total": 245, "paid": 0, "waived": 0, "balance": 245,
  "patient": { "id": "01jd...", "patient_no": "GNH-000123", "full_name": "Wanjiku Kamau", "phone": "254712345678" },
  "visit": { "id": "01jh...", "visit_no": "V-000042", "status": "active" },
  "items": [
    { "id": "01jy...", "category": "pharmacy", "description": "Amoxicillin 500mg capsule", "quantity": 15, "unit_price": 15, "amount": 225, "paid": false },
    { "id": "01jz...", "category": "pharmacy", "description": "Paracetamol 500mg tablet", "quantity": 10, "unit_price": 2, "amount": 20, "paid": false }
  ],
  "payments": [],
  "settled_at": null,
  "allowed_actions": ["pay_mpesa", "pay_cash"]
}
```

`status` is one of:
- `open`: there's a balance
- `settled`: the balance is 0
- `void`: reserved

## Paying

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/bills/01jx.../payments/mpesa \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"phone":"0712345678"}'
```

**200** `"M-Pesa prompt sent to the patient's phone."` returns `{payment, bill}`:
- The prompt is sent for the full balance, with account reference `<prefix>B000042`.
- Safaricom's callback arrives at the **same** callback URL as appointment payments (see [settings.md](settings.md)). When the payment succeeds, the bill becomes `settled`.
- Poll `GET /bills/{id}` every 3–5 s while the prompt is open.

| Endpoint | Message |
|---|---|
| cash | `Cash payment recorded.` |
| waive | `Bill waived.` |
| any, nothing owed | 422 `This bill has nothing outstanding.` |
| waive, disabled | 422 `Fee waivers are disabled in the billing settings.` |

Every payment and waiver is audited as `bill_payment_received` or `bill_waived`, with the amount, method, reference or reason.

At reception, an unpaid bill shows as the `unpaid_bill` blocker when the patient's card is scanned for checkout. See [reception-checkout.md](reception-checkout.md).
