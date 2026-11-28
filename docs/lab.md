# Laboratory: Orders, Samples & Results

During a visit the **doctor sends the patient to the lab** by ordering one or more tests. The **lab** collects the sample(s), labels each specimen and **records the results**. Results are flagged automatically against reference ranges, and **critical values** are called out. The doctor sees the results on the visit or the patient record.

```mermaid
stateDiagram-v2
    [*] --> ordered: doctor orders tests
    ordered --> sample_collected: lab collects (specimen labels printed)
    sample_collected --> in_progress: first test resulted
    in_progress --> completed: all tests resulted
    sample_collected --> completed: single test resulted
    ordered --> cancelled
    sample_collected --> cancelled: before any result
```

Each order has one **item per test**. An item is `pending` → `collected` → `resulted`, or `cancelled`.

| Permission | Allows | Default roles |
|---|---|---|
| `lab_orders.create` | order tests | doctor |
| `lab_orders.view` | worklist, orders, results | doctor, nurse, lab technician, admins |
| `lab_orders.collect` | collect samples | lab technician, nurse |
| `lab_orders.record_results` | enter results | lab technician |
| `lab_orders.update` | cancel an order (before results) | doctor, lab technician |
| `lab_orders.view_own` | patient app: own completed results | patient |

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/lab-tests` | Test catalogue with parameters and reference ranges |
| POST | `/api/v1/visits/{id}/lab-orders` | **Doctor:** send the patient to the lab |
| GET | `/api/v1/lab-orders` | **Lab worklist:** open orders, STAT first |
| GET | `/api/v1/lab-orders/{id}` | Order with items and results |
| POST | `/api/v1/lab-orders/{id}/collect` | Collect samples, which assigns specimen labels |
| POST | `/api/v1/lab-order-items/{id}/results` | Record a test's results |
| POST | `/api/v1/lab-orders/{id}/cancel` | Cancel (before any result) |
| GET | `/api/v1/visits/{id}/lab-orders` · `/api/v1/patients/{id}/lab-orders` | Doctor's view of results |
| GET | `/api/v1/me/lab-results` | Patient app: completed results |
| POST | `/api/v1/lab/scan` | Scan a wristband: is this the right patient? (see [Verify patient](#verify-the-patient-at-the-lab-scan)) |

## Test catalogue

The catalogue is seeded in every environment, and you can extend it:

| Code | Test | Specimen | Parameters |
|---|---|---|---|
| `FBC` | Full blood count | blood | `HB` g/dL (12–17.5), `WBC` ×10⁹/L (4–11), `PLT` ×10⁹/L (150–400) |
| `MAL-RDT` | Malaria RDT | blood | `RESULT`: Negative / Positive (P. falciparum) / Positive (non-falciparum) / Invalid |
| `RBS` | Random blood sugar | blood | `GLU` mmol/L (3.9–7.8) |
| `HBA1C` | HbA1c | blood | `HBA1C` % (4–5.6) |
| `UEC` | Urea, electrolytes & creatinine | blood | `NA`, `K`, `UREA`, `CREAT` |
| `CRP` | C-reactive protein | blood | `CRP` mg/L (≤ 10) |
| `LIPID` | Lipid profile | blood | `TC`, `HDL`, `LDL`, `TG` |
| `URINALYSIS` | Urinalysis dipstick | urine | `PROTEIN`, `GLUCOSE`, `LEUK` (Negative…3+), `NITRITE` |
| `HPYLORI` | H. pylori stool antigen | stool | `RESULT` Negative / Positive |
| `STOOL-OC` | Stool ova & cysts | stool | `FINDINGS` (free text) |
| `PDT` | Pregnancy test | urine | `RESULT` Negative / Positive |

Each parameter has a `value_type`:
- `numeric`: checked against the reference and critical ranges
- `choice`: must be one of `choices`. Some choices are marked abnormal
- `text`: free text

## POST `/visits/{id}/lab-orders`

| Field | Rules |
|---|---|
| `tests` | required, 1–20 test codes |
| `priority` | `stat` \| `urgent` \| `routine` (default) |
| `clinical_notes` | optional ≤2000, e.g. "Fever 3 days, rule out malaria" |
| `consultation_id` | optional, links the order to the doctor's consultation |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/visits/01jh.../lab-orders \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"tests":["FBC","MAL-RDT"],"priority":"urgent","clinical_notes":"Fever 3 days"}'
```

**201** `"Lab order LAB-000123 sent to the lab."`

| Status | Message |
|---|---|
| 422 | `errors.tests: ["One or more tests are unknown or inactive: XRAY."]` |
| 422 | `Lab tests can only be ordered for a patient with an active visit.` |

## Lab order object

```json
{
  "id": "01jr...",
  "order_no": "LAB-000123",
  "status": "in_progress",
  "priority": "urgent",
  "clinical_notes": "Fever 3 days",
  "patient": { "id": "01jd...", "patient_no": "GNH-000123", "full_name": "Wanjiku Kamau", "gender": "female", "age": 36 },
  "visit": { "id": "01jh...", "visit_no": "V-000042", "location": "Triage" },
  "ordered_by": "Dr. Asha Kaur",
  "ordered_at": "2026-11-30T09:30:00+03:00",
  "collected_at": "2026-11-30T09:40:00+03:00",
  "collected_by": "Lab Technician",
  "completed_at": null,
  "has_abnormal": true,
  "has_critical": false,
  "items": [
    {
      "id": "01js...",
      "test": { "code": "FBC", "name": "Full blood count", "specimen_type": "blood", "section": "haematology" },
      "status": "resulted",
      "specimen_label": "LAB-000123-1",
      "resulted_at": "2026-11-30T10:20:00+03:00",
      "resulted_by": "Lab Technician",
      "result_notes": null,
      "has_abnormal": true,
      "has_critical": false,
      "results": [
        { "parameter": "HB", "name": "Haemoglobin", "value": "10.9", "unit": "g/dL", "reference_range": "12–17.5", "flag": "low" }
      ]
    }
  ],
  "allowed_actions": ["record_results", "cancel"]
}
```

`flag` is one of:

| `flag` | Meaning |
|---|---|
| `normal` | within range |
| `low`, `high` | outside range |
| `critical_low`, `critical_high` | dangerous value: inform the doctor immediately |
| `abnormal` | an abnormal choice (e.g. malaria positive) |

The reference range is saved with each result, so later catalogue changes don't alter old reports.

## GET `/lab-orders` (worklist)

By default this lists open orders (`ordered`, `sample_collected`, `in_progress`), **STAT → urgent → routine**, oldest first.

Filters:
- `status`, `priority`, `date` (`YYYY-MM-DD`)
- `q`: order number, specimen label, or patient name / phone / number
- `per_page`

## POST `/lab-orders/{id}/collect`

Body: `items` (optional list of item IDs; default all pending items). Each collected item gets a **specimen label** `LAB-000123-1`, `LAB-000123-2`, … for the tube or container. Print it as a barcode or QR.

**200** `"Samples collected. Label the specimens."` Returns 422 `"There are no samples left to collect for this order."` when everything is already collected.

## POST `/lab-order-items/{id}/results`

Body: `results`, an object of parameter code → value, plus an optional `notes`.

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/lab-order-items/01js.../results \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"results":{"HB":"10.9","WBC":"7.2","PLT":"250"}}'
```

**200** returns the whole order, with one of these messages:
- `"Results recorded."`
- `"Results recorded. Some values are outside the reference range."`
- `"Results recorded. CRITICAL values: inform the doctor immediately."`

When the last test is resulted, the order becomes `completed`.

**422 examples:**

```json
{ "errors": {
  "results.HB": ["Haemoglobin must be a number in g/dL."],
  "results.PLT": ["Enter a result for Platelets."],
  "results.XYZ": ["This test has no such parameter."]
} }
```

Other 422 messages:
- `Collect the sample before entering results.`
- `Results for this test have already been recorded.`
- `This lab order is completed.`

## POST `/lab-orders/{id}/cancel`

Body: `reason` (required). Allowed only before any result is recorded. Otherwise you get **422** `"Some results are already recorded. This order can no longer be cancelled."`.

All lab actions are audited: `lab_ordered`, `lab_sample_collected`, `lab_results_recorded` (with abnormal and critical flags) and `lab_order_cancelled`.
