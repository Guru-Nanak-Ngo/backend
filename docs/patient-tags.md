# Patient Identification Tags (QR / RFID)

Fast, reliable patient identification. Staff register reusable **tags** (wristbands or cards). A tag is **paired** to a patient's active [visit](visits.md), and anyone with scan permission can identify the patient by scanning it. When the patient is **checked out, the tag is released automatically** and can be paired to the next patient.

```mermaid
stateDiagram-v2
    [*] --> available: generate batch / register RFID card
    available --> assigned: pair (scan tag + patient/visit)
    assigned --> available: visit checkout (automatic) / manual release / replaced
    assigned --> lost: mark lost (assignment released)
    available --> lost: mark lost
    available --> retired: retire
    lost --> retired: retire
```

Each tag has:
- **`code`**, e.g. `GNH-TAG-000123`. Print it as a **QR code**; `qr_payload` is the exact string to encode. It contains **no patient data**, so a lost wristband reveals nothing.
- **`rfid_uid`** (optional), the chip's UID. One tag can have both a printed QR code and an RFID chip, and scanning either one finds the same tag.

Rules:
- A tag is paired to at most one patient.
- A patient wears at most one tag. Pairing a second one needs `replace: true`.
- Lost and retired tags can't be paired.
- Every pair, release and scan is written to the [audit log](audit-logs.md). A scan that identifies a patient is logged as a `viewed` access to that patient's record, including who scanned and why.

## Permissions

| Permission | Allows | Default roles |
|---|---|---|
| `tags.view` | list/view tags | admin, receptionist, nurse |
| `tags.manage` | generate, register, edit, retire | admin, receptionist |
| `tags.assign` | pair, release, mark lost | admin, receptionist, nurse |
| `tags.scan` | identify a patient by scanning | admin, receptionist, nurse, doctor, pharmacist, lab technician |

## Endpoints

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/tags` | `tags.view` |
| POST | `/api/v1/tags/batch` | `tags.manage` |
| POST | `/api/v1/tags` | `tags.manage` |
| GET | `/api/v1/tags/{id}` | `tags.view` |
| PATCH | `/api/v1/tags/{id}` | `tags.manage` |
| POST | `/api/v1/tags/pair` | `tags.assign` |
| POST | `/api/v1/tags/{id}/release` | `tags.assign` |
| POST | `/api/v1/tags/{id}/lost` | `tags.assign` |
| POST | `/api/v1/tags/{id}/retire` | `tags.manage` |
| POST | `/api/v1/tags/scan` | `tags.scan` (120/min per user) |

Wherever the API accepts `value`, you can send **whatever the scanner produced**:

| Input | Example |
|---|---|
| QR / typed code | `GNH-TAG-000123`, `gnh-tag-123`, `GNHTAG000123`, ` gnh tag 123 ` |
| RFID UID (hex) | `04:A1:B2:C3:D4:E5:F6`, `04a1b2c3d4e5f6`, `04-A1-B2-C3-D4-E5-F6` |
| RFID UID (decimal, common with USB readers) | `2712847316` (matches hex `A1B2C3D4`) |

## Tag object

```json
{
  "id": "01jk...",
  "code": "GNH-TAG-000123",
  "qr_payload": "GNH-TAG-000123",
  "rfid_uid": "04A1B2C3D4E5F6",
  "has_rfid": true,
  "label": "Wristbands A",
  "status": "assigned",
  "lost_at": null,
  "paired_to": {
    "patient": { "id": "01jd...", "patient_no": "GNH-000123", "full_name": "Wanjiku Kamau" },
    "visit": { "id": "01jh...", "visit_no": "V-000042" },
    "assigned_at": "2026-11-30T08:55:00+03:00",
    "assigned_by": "Front Desk",
    "released_at": null, "released_by": null, "release_reason": null
  },
  "history": [ "… only on GET /tags/{id}: every past pairing, newest first" ],
  "created_at": "2026-11-29T10:00:00+03:00"
}
```

`status` is `available`, `assigned`, `lost` or `retired`. `release_reason` is `checkout`, `manual`, `replaced`, `lost` or `retired`.

---

## Inventory

### POST `/tags/batch`: generate QR tags for printing

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/tags/batch \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"count":50,"label":"Wristbands B"}'
```

- `count` is 1–200.
- **201:** `"50 tags generated (GNH-TAG-000201 – GNH-TAG-000250)."` The list contains each tag's `qr_payload`, ready to render on a label sheet.

### POST `/tags`: register one tag (e.g. a blank RFID card)

Body: `rfid_uid?`, `label?`. The UID is normalised: uppercase hex, separators removed.
- **201:** `"Tag GNH-TAG-000251 registered."`
- **422:** `"This RFID chip is already registered to another tag."`, or `"The RFID UID must be 4–32 hexadecimal characters (separators allowed)."`

### PATCH `/tags/{id}`

`rfid_uid` links a chip to an existing QR wristband; `null` removes it. You can also change `label`.

### GET `/tags`

Filters: `status`, `label`, `q` (code or UID), `per_page` (≤200). `meta.counts` gives totals per status, e.g. `{"available": 180, "assigned": 17, "lost": 3}`.

### POST `/tags/{id}/lost` · `/tags/{id}/retire`

Body: `note?`. Releases any active pairing first. Scanning a lost tag later shows a red alert.

---

## Pairing

### POST `/tags/pair`

| Field | Rules |
|---|---|
| `value` | required. Scanned QR code or RFID UID |
| `visit_id` | the patient's active visit, **or** |
| `patient_id` | uses the patient's active visit |
| `open_visit` | with `patient_id`: open an outpatient visit if none is active (needs `visits.open`) |
| `replace` | `true` to swap the patient's current tag for this one |

Visits normally already exist, because appointment check-in opens them. Typical reception flow: check the patient in, then scan a wristband and pair it with `patient_id`.

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/tags/pair \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"value":"GNH-TAG-000123","patient_id":"01jd..."}'
```

**200:** `"Tag GNH-TAG-000123 paired to GNH-000123."` with the tag object. Pairing the same tag to the same patient again changes nothing.

| Status | Message |
|---|---|
| 404 | `This tag is not registered.` |
| 409 | `This tag is already paired to GNH-000077. Release it first.` |
| 409 | `This patient already wears tag GNH-TAG-000050. Send replace=true to swap it.` |
| 422 | `This tag is marked lost and cannot be paired.` |
| 422 | `The patient has no active visit. Check them in or open a visit first (or send open_visit=true).` |
| 422 | `The visit must be an active visit of this patient.` |

### POST `/tags/{id}/release`

Body: `note?`. Manual unpairing, e.g. a damaged band. Normally you don't need this, because **checkout releases tags automatically**. Returns 422 `"This tag is not paired to a patient."` if the tag isn't paired.

---

## Identify a patient: POST `/tags/scan`

| Field | Rules |
|---|---|
| `value` | required. Whatever the scanner produced |
| `purpose` | optional, stored in the audit log, e.g. `medication`, `lab_sample`, `consultation` |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/tags/scan \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"value":"04:a1:b2:c3:d4:e5:f6","purpose":"medication"}'
```

```json
{
  "success": true,
  "message": "Patient identified.",
  "data": {
    "tag": { "id": "01jk...", "code": "GNH-TAG-000123", "status": "assigned", "has_rfid": true },
    "patient": { "id": "01jd...", "patient_no": "GNH-000123", "full_name": "Wanjiku Kamau", "gender": "female", "date_of_birth": "1990-04-12", "age": 36, "phone": "254712345678" },
    "visit": { "id": "01jh...", "visit_no": "V-000042", "type": "outpatient", "status": "active", "location": "Triage", "...": "full visit object" },
    "appointments_today": [
      { "id": "01je...", "reference": "APT-7K3QX9", "start_at": "2026-11-30T09:00:00+03:00", "status": { "value": "checked_in", "label": "Checked in" }, "department": "General OPD", "practitioner": "Dr. Asha Kaur", "queue_number": 4 }
    ],
    "alerts": []
  }
}
```

- **Unpaired tag:** `message: "Tag found."`, `patient: null`, and `alerts: [{"level":"info","message":"This tag is not paired to a patient."}]`.
- **Lost or retired tag:** a `danger` alert, e.g. *"This tag was reported lost on 28 Nov 2026 14:10. Confirm the patient's identity before continuing."*
- **Unknown value:** 404 `"This tag is not registered."`

> Always show `full_name` + `date_of_birth` prominently, so staff can confirm two identifiers with the patient, as is standard practice in clinical settings.

---

## Frontend guide

**Printing QR wristbands (React).** Generate a batch, then render each `qr_payload` with a QR library (e.g. `qrcode.react`). Print the `code` underneath in large text, so staff can type it if scanning fails. Each label needs only the code: no patient name.

**Keyboard-wedge USB/NFC readers.** These readers "type" the UID and press Enter.
- Keep a focused (it can be visually hidden) `<input>` on scan screens.
- On `Enter`, send its value to `/tags/scan` or `/tags/pair` and clear it.
- Ignore inputs shorter than 4 characters, and debounce repeat reads of the same value within 1–2 seconds.
- You don't need to know the UID format: hex, colon-separated and decimal output all work.

**Camera QR scanning (web or mobile).** Send the decoded text as `value`.

**Phone NFC (mobile app).** Read the tag's UID (on Android, `Tag.getId()`; send it as a hex string) and send it as `value`. Register new cards the same way, with `POST /tags` `{ "rfid_uid": "<uid>" }`.

**Suggested screens:**
- Reception: check in → "Scan wristband" → pair.
- Wards, lab, pharmacy: a "Scan patient" button → identity card with alerts.
- Admin: tag inventory with status counts and lost-tag reports.


## Checkout at reception

Reception scans the card to check the patient out, which also unpairs the card. See [reception-checkout.md](reception-checkout.md).
