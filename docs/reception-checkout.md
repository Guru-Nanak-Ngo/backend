# Reception Checkout: Scan the Patient's Card

When the patient is done with the doctor, lab and pharmacy, they come back to **reception**. The receptionist **scans the patient's card** (QR code or RFID), sees what is still open, and **checks them out**. Checking out **unpairs the card**, so it goes straight back into the card box for the next patient.

```mermaid
flowchart TD
    A[Patient arrives at reception] --> B[Scan card: POST /visits/checkout/scan]
    B --> C{Preview}
    C -->|blocker: unpaid bill| D[Take payment: POST /bills/id/payments/...]
    D --> B
    C -->|warnings only, or none| E[Confirm: same call with confirm=true]
    E --> F[Visit checked out]
    F --> G[Card unpaired: status available]
    G --> H[Return the card to the card box]
```

| | |
|---|---|
| **Endpoint** | `POST /api/v1/visits/checkout/scan` |
| **Permissions** | `visits.checkout` **and** `tags.scan`. By default: receptionist, nurse, hospital admin, super admin |
| **Rate limit** | same as `/tags/scan` |

| Body | Rules |
|---|---|
| `value` | required. The scanned QR payload (`GNH-TAG-000016`, any case or spacing) or the RFID UID (`04:A1:B2:C3:D4`, `04a1b2c3d4`, …) |
| `confirm` | `false` (default) **previews** and changes nothing. `true` **checks out** |
| `reason` | optional ≤500. Default: `Checked out at reception (card scan)` |

## Step 1: preview (`confirm: false`)

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/visits/checkout/scan \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"value":"GNH-TAG-000016"}'
```

**200:**

```json
{
  "success": true,
  "message": "Cannot check out yet.",
  "data": {
    "patient": { "id": "01jd...", "patient_no": "GNH-000123", "full_name": "Amina Odhiambo", "gender": "female", "age": 36, "phone": "254712345678" },
    "visit": { "id": "01jh...", "visit_no": "V-000042", "status": "active", "...": "see visits.md" },
    "cards": [ { "code": "GNH-TAG-000016", "status": "assigned", "has_rfid": true } ],
    "can_checkout": false,
    "blockers": [
      { "code": "unpaid_bill", "message": "This visit has an unpaid bill of KES 1,250. Collect payment or waive it before checkout.", "bill_id": "01jx...", "amount": 1250 }
    ],
    "warnings": [
      { "code": "open_prescription", "message": "Prescription RX-000123 not yet collected from the pharmacy.", "reference": "RX-000123" }
    ],
    "checklist": {
      "bill": { "id": "01jx...", "bill_no": "BILL-000042", "total": 1250, "balance": 1250, "status": "open" },
      "open_prescriptions": ["RX-000123"],
      "open_lab_orders": [],
      "consultation_completed": true
    }
  }
}
```

`message` is `"Ready to check out."` when `can_checkout` is true.

### Blockers (checkout is refused)

| `code` | When | What to do |
|---|---|---|
| `unpaid_bill` | the visit bill has a balance, **and** settings `pharmacy.billing_enabled` and `pharmacy.block_checkout_with_balance` are on | take payment with `POST /bills/{bill_id}/payments/mpesa`, `/cash` or `/waive` (see [billing.md](billing.md)), then scan again |

### Warnings (allowed, but tell the patient or staff)

| `code` | Message |
|---|---|
| `open_prescription` | `Prescription RX-000123 not yet collected from the pharmacy.` |
| `open_lab_order` | `Lab order LAB-000045 is still in progress.` |
| `consultation_open` | `The doctor has not completed the consultation.` |

The preview is logged in the audit trail as a patient record view (`viewed`, `via: checkout_scan`).

## Step 2: confirm (`confirm: true`)

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/visits/checkout/scan \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"value":"04:a1:b2:c3:d4","confirm":true}'
```

**200:**

```json
{
  "success": true,
  "message": "Patient checked out. Card GNH-TAG-000016 is free to reuse.",
  "data": {
    "checked_out": true,
    "visit": { "id": "01jh...", "status": "checked_out", "closed_at": "2026-11-30T12:05:00+03:00", "...": "..." },
    "released_cards": [ { "code": "GNH-TAG-000016", "status": "available", "has_rfid": true } ],
    "warnings": []
  }
}
```

What happens on confirm:
1. The visit is closed with the reason given.
2. **Every card paired to the visit is unpaired.** The assignment ends with release reason `checkout`, and the card's status becomes `available`, ready to pair to the next patient (see [patient-tags.md](patient-tags.md)).
3. The audit log records `visit_checked_out` with `via: card_scan`, the card, and any warnings that were acknowledged, plus a card release entry for each card.

The preview and the confirm always re-check against the live data. If a bill was added between the two scans, confirming returns 422.

## Errors

| Status | Message | Cause |
|---|---|---|
| 404 | `This tag is not registered.` | unknown QR or RFID |
| 422 | `This card is not paired to a patient with an active visit.` | blank card, or the patient was already checked out (the card was released then) |
| 422 | `This card was reported lost. Find the patient by name to check them out.` | lost card (`retired` cards get the same message with "retired") |
| 422 | `This visit has an unpaid bill of KES 1,250. Collect payment or waive it before checkout.` | blocker, on confirm |
| 403 | `You do not have permission to perform this action.` | e.g. doctor, pharmacist or lab technician |

Without a card (lost, forgotten, or a walk-out), find the visit (`GET /visits?q=`) and use `POST /visits/{id}/checkout`. It applies the same unpaid-bill rule and also unpairs any card (see [visits.md](visits.md)).

## Screen guide (React web / Flutter)

1. **Scanner field:**
   - **Desk readers:** USB QR and RFID desk readers act as a keyboard. They type the code into the **focused** input and press Enter, so keep a hidden or always-focused field and submit on Enter.
   - **Mobile:** use the camera QR scanner, or read the NFC/RFID UID and send it as-is. Any format is accepted.
2. **Preview screen:**
   - the patient's name, number and photo (if any), so the receptionist can confirm identity
   - a **red** banner for each blocker. For `unpaid_bill`, show the balance and a **Take payment** button that opens the bill (`bill_id`), offering M-Pesa or cash, then rescans automatically after payment
   - an **amber** list of warnings ("Prescription not collected", and so on)
   - a green **Check out** button, enabled when `can_checkout` is true. It sends the same `value` with `confirm: true`
3. **Success screen:** "Checked out. Return card **GNH-TAG-000016** to the card box." Then clear the field for the next scan.
4. **Errors:** show `message`. For "not paired" or "lost", offer **Search patient** to fall back to the manual checkout.
