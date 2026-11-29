# Pharmacy: Prescriptions, Dispensing & Stock

After the lab, the patient goes **back to the doctor**: the doctor queue flags them as **results ready**, with a critical marker when needed. The doctor **prescribes**, and the patient goes to the **pharmacy**. The pharmacist sees the prescription in the queue and dispenses it, and stock is deducted. If **pharmacy billing** is switched on in settings, the drugs are added to the patient's **visit bill** (see [billing.md](billing.md)).

```mermaid
flowchart LR
    LAB[Lab results ready] --> DQ[Doctor queue: lab.results_ready]
    DQ --> RX[Doctor: POST /visits/{id}/prescriptions]
    RX --> Q[Pharmacy queue: GET /prescriptions]
    Q -->|billing off| D[POST /prescriptions/{id}/dispense]
    Q -->|billing on, pay before dispense| C[POST /prescriptions/{id}/charge]
    C --> P[Pay the bill: M-Pesa / cash / waiver]
    P --> D
    Q -->|billing on, bill to visit| D2[Dispense: drugs added to the visit bill]
    D2 --> CO[Bill settled before checkout]
```

## Settings: `pharmacy` group

`PUT /api/v1/settings/pharmacy` requires `settings.manage_payments`.

| Key | Default | Meaning |
|---|---|---|
| `billing_enabled` | `false` | Bill patients for drugs dispensed |
| `payment_timing` | `before_dispense` | `before_dispense`: the pharmacist charges the bill and the patient must pay or be waived before the drugs are handed over. `at_checkout`: drugs are dispensed now, added to the visit bill, and paid before checkout. |
| `block_checkout_with_balance` | `true` | With billing on, `POST /visits/{id}/checkout` is refused while the bill has a balance |

| Billing | Timing | What the pharmacist does |
|---|---|---|
| off | n/a | **Dispense.** No bill. |
| on | `before_dispense` | **Charge**, then collect payment, then **Dispense** |
| on | `at_checkout` | **Dispense.** The bill is created automatically. Reception collects payment before checkout. |

## Permissions

| Permission | Allows | Default roles |
|---|---|---|
| `prescriptions.create` | prescribe, prescription draft from notes | doctor |
| `prescriptions.view` | pharmacy queue, prescriptions | doctor, nurse, pharmacist, admins |
| `prescriptions.dispense` | charge and dispense | pharmacist |
| `prescriptions.update` | cancel (before payment) | doctor |
| `prescriptions.view_own` | patient app | patient |
| `pharmacy.view` / `pharmacy.create` / `pharmacy.update` | catalogue and stock | pharmacist (admins can view) |
| `payments.collect` | M-Pesa and cash at the counter | pharmacist, receptionist, accountant |

## Endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/appointments/doctor-queue` | Includes `lab` on every entry (below) |
| GET | `/api/v1/drugs` | Catalogue with price and stock (`q`, `low_stock`, `include_inactive`) |
| POST · PATCH | `/api/v1/drugs` · `/api/v1/drugs/{code}` | Add or edit a drug |
| POST | `/api/v1/drugs/{code}/stock` | Restock, adjust or return |
| GET | `/api/v1/drugs/{code}/movements` | Stock ledger |
| GET | `/api/v1/consultations/{id}/prescription-draft` | Prefill from the medications in the consultation notes |
| POST | `/api/v1/visits/{id}/prescriptions` | **Doctor:** prescribe and send to the pharmacy |
| GET | `/api/v1/visits/{id}/prescriptions` · `/api/v1/patients/{id}/prescriptions` | History |
| GET | `/api/v1/prescriptions` | **Pharmacy queue:** open prescriptions, oldest first |
| GET | `/api/v1/prescriptions/{id}` | One prescription |
| POST | `/api/v1/prescriptions/{id}/charge` | Add the drugs to the visit bill (billing on) |
| POST | `/api/v1/prescriptions/{id}/dispense` | Hand over the drugs and deduct stock |
| POST | `/api/v1/prescriptions/{id}/cancel` | Cancel (doctor, before payment) |
| GET | `/api/v1/me/prescriptions` | Patient app |

To identify the patient at the counter, scan their wristband with `POST /api/v1/tags/scan`. The pharmacist has `tags.scan`.

## Back to the doctor: `lab` on the doctor queue

Each entry of `GET /appointments/doctor-queue` has:

```json
"lab": { "open": 0, "ready": 1, "results_ready": true, "critical": true, "latest_completed_at": "2026-11-30T10:20:00+03:00" }
```

- `lab` is `null` when the patient has no lab orders.
- `results_ready` is true when every order is complete. Those patients appear right after the doctor's in-progress consultation.
- `critical` is true when any result is critical. Show it in red.

Keep the appointment **in progress** while the patient is at the lab, so they stay on your queue. If `visits.auto_checkout_on_completion` is on, completing the appointment doesn't check the visit out while there are open lab orders, open prescriptions or a blocking bill.

## Drug catalogue & stock

Drug object:

```json
{
  "code": "AMOX500", "name": "Amoxicillin", "generic_name": null, "form": "capsule", "strength": "500mg",
  "display_name": "Amoxicillin 500mg capsule", "unit": "capsule", "unit_price": 15,
  "stock_quantity": 585, "reorder_level": 100, "low_stock": false, "in_stock": true, "is_active": true
}
```

**POST `/drugs`:**
- `code` (unique, letters, numbers, `-` and `_`, saved in upper case), `name`, `form`, `unit`, `unit_price`
- optional: `generic_name`, `strength`, `reorder_level`, `stock_quantity` (opening stock, recorded as a restock)

**POST `/drugs/{code}/stock`** body `{change, reason, note?, reference?}`:

| `reason` | `change` | Notes |
|---|---|---|
| `restock` | positive | `reference`, e.g. the delivery note |
| `return` | positive | patient or ward returns |
| `adjustment` | positive or negative | **`note` required** ("expired", "count correction") |

Stock can never go negative: `422 "Only 3 bottles of Amoxicillin 125mg/5ml suspension in stock."`. Dispensing deducts stock automatically, with reason `dispense` and reference `RX-000123`. Restocks and adjustments are audited (`stock_adjusted`), and catalogue edits such as price changes are audited as `updated`.

`low_stock` means `stock_quantity` is at or below `reorder_level`. `GET /drugs?low_stock=1` gives the reorder list.

## POST `/visits/{id}/prescriptions`

| Field | Rules |
|---|---|
| `items` | required, 1–30 |
| `items.*.drug` | catalogue code, **or** |
| `items.*.drug_name` | free text for a drug the hospital doesn't stock |
| `items.*.dose` | e.g. `500mg`, `1g` |
| `items.*.dose_units` | units per dose (tablets, ml…). Default 1 |
| `items.*.route` | default `oral` |
| `items.*.frequency` | `od` `bd` `tds` `qid` `nocte` `stat` `weekly` `prn`, or words like "three times a day", "1x3", "8 hourly" |
| `items.*.duration_days` | 1–365 |
| `items.*.quantity` | optional. **Worked out** as dose_units × doses per day × days. Bottles, tubes and inhalers default to 1. Required for `prn`, or when there's no duration. |
| `items.*.instructions` | ≤500, e.g. "After meals" |
| `notes` | e.g. the diagnosis |
| `consultation_id` | optional link to the consultation |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/visits/01jh.../prescriptions \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"items":[{"drug":"AMOX500","dose":"500mg","frequency":"tds","duration_days":5},{"drug":"PARA500","dose":"1g","dose_units":2,"frequency":"tds","duration_days":3}],"notes":"Acute tonsillitis"}'
```

**201** `"Prescription RX-000123 sent to the pharmacy."`

**422 examples:**

```json
{ "errors": { "items.0.quantity": ["Enter the quantity to dispense for Paracetamol 500mg tablet."] } }
{ "errors": { "items.0.drug": ["Unknown or inactive drug: XYZ."] } }
{ "errors": { "items.0.drug_name": ["Pick a drug from the catalogue or type its name."] } }
```

Also 422 `"Prescriptions can only be written for a patient with an active visit."`

### Prefill from the AI consultation notes

`GET /consultations/{id}/prescription-draft` takes each medication in the signed (or draft) notes and returns:
- `from_notes`: the medication as written
- the best catalogue match (`drug`, or `null`)
- the parsed `frequency` and `duration_days` ("2 weeks" becomes 14)
- a suggested `quantity`

The doctor reviews the list and posts it to `/visits/{id}/prescriptions`.

## Prescription object

```json
{
  "id": "01jt...",
  "prescription_no": "RX-000123",
  "status": "awaiting_payment",
  "notes": "Acute tonsillitis",
  "patient": { "id": "01jd...", "patient_no": "GNH-000123", "full_name": "Wanjiku Kamau", "gender": "female", "age": 36, "phone": "254712345678" },
  "visit": { "id": "01jh...", "visit_no": "V-000042" },
  "prescribed_by": "Dr. Asha Kaur",
  "prescribed_at": "2026-11-30T10:40:00+03:00",
  "charged_at": "2026-11-30T10:50:00+03:00",
  "dispensed_at": null,
  "items": [
    {
      "id": "01jv...", "drug_name": "Amoxicillin 500mg capsule", "drug": { "code": "AMOX500", "stock_quantity": 585, "...": "..." },
      "in_catalogue": true, "dose": "500mg", "dose_units": 1, "route": "oral", "frequency": "tds", "duration_days": 5,
      "quantity": 15, "instructions": null, "status": "pending",
      "substitute": null, "charged_quantity": 15, "unit_price": 15, "quantity_dispensed": null, "pharmacist_note": null
    }
  ],
  "billing": { "enabled": true, "payment_timing": "before_dispense", "amount_due": 225 },
  "dispense_blocked_reason": "Payment of KES 225 is required before dispensing.",
  "allowed_actions": ["charge", "collect_payment", "cancel"]
}
```

**Statuses:**

| Prescription `status` | Meaning |
|---|---|
| `pending` | at the pharmacy |
| `awaiting_payment` | charged to the bill, waiting for payment |
| `dispensed` | everything handed over |
| `partially_dispensed` | done, but some items were not given (out of stock, not stocked, or quantity 0) |
| `cancelled` | cancelled |

Item `status` is `pending`, `dispensed`, `not_dispensed` or `cancelled`.

**`allowed_actions`:**
- `charge`: billing is on and the prescription isn't paid
- `collect_payment`: awaiting payment, and the viewer can collect. Pay the bill (`bill_id` from the charge response, or `GET /visits/{id}/bill`).
- `dispense`: nothing blocks it. Otherwise `dispense_blocked_reason` says why.
- `cancel`

## The dispensing plan

`POST /prescriptions/{id}/charge` and `POST /prescriptions/{id}/dispense` (when the prescription hasn't been charged) accept an optional `items` list. If you leave it out, every item is given as prescribed.

```json
{ "items": [
  { "id": "01jv...", "drug": "AMOXSYR", "quantity": 1, "note": "Child cannot swallow capsules" },
  { "id": "01jw...", "quantity": 0, "note": "Patient has some at home" }
] }
```

- `drug` substitutes another catalogue drug.
- `quantity: 0` doesn't give the item; it's marked `not_dispensed`.
- Free-text drugs that aren't stocked are automatically `not_dispensed` with the note "Not stocked by the hospital pharmacy. Buy outside."
- More than the stock on hand gives `422 errors.items.0.quantity: ["Only 3 bottles of … in stock. Dispense fewer or mark it not dispensed (quantity 0)."]`.

### POST `/prescriptions/{id}/charge` (billing on)

The plan's drugs become pharmacy lines on the visit bill. Charging again before payment replaces those lines.

- **200** `"KES 225 added to the bill. Collect payment, then dispense."`. The response includes `bill_id`.
- **422** `"Pharmacy billing is turned off. Dispense directly."`
- **409** `"An M-Pesa payment for this bill is in progress. Wait for it to complete before changing the bill."`

### POST `/prescriptions/{id}/dispense`

**Responses:**
- **200** `"Drugs dispensed."`, or `"Dispensed. Some items were not given; the patient has been told where to get them."`
- After a charge, the **charged plan** is dispensed and any `items` in the body are ignored. That way what was paid for is exactly what's handed over.

| 422 message | When |
|---|---|
| `Confirm the items and charge the bill before dispensing.` | billing on, `before_dispense`, not charged yet |
| `Payment of KES 225 is required before dispensing.` | charged but not paid or waived |
| `This prescription is dispensed.` | already done |

With `at_checkout`, dispensing adds the dispensed drugs to the visit bill as unpaid lines.

### POST `/prescriptions/{id}/cancel`

Body: `{reason}` (`prescriptions.update`). This removes any unpaid charges from the bill. Once paid, cancelling gives `422 "These items are already paid and can no longer be changed."`.

All actions are audited: `prescription_created`, `prescription_charged`, `prescription_dispensed` (with what was and wasn't given) and `prescription_cancelled`.

## Screens (React / Flutter)

1. **Doctor queue:** show a "Lab results ready" chip (red when `lab.critical`). Tap it to show `GET /visits/{id}/lab-orders`.
2. **Prescribe:** use the drug picker (`GET /drugs?q=`) and show `in_stock` / `low_stock`. Offer "Use notes" via `/prescription-draft`, then submit.
3. **Pharmacy queue:** poll `GET /prescriptions` every 15–30 s. Show `billing.amount_due` and `dispense_blocked_reason`.
4. **Counter:**
   1. Scan the wristband (`/tags/scan`) and open the prescription.
   2. Adjust the quantities and substitutions.
   3. Charge, then send the M-Pesa prompt (`POST /bills/{id}/payments/mpesa`), polling `GET /bills/{id}` until `status = settled`, or take cash.
   4. Dispense, and print the labels from `items` (drug, dose, frequency, instructions).
