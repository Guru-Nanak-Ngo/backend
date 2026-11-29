# Visits (Check-in → Checkout)

A **visit** is a patient's time in the hospital, from arrival or admission to checkout. Identification tags ([patient-tags.md](patient-tags.md)) are paired to the visit and **released automatically at checkout**.

- A patient has **at most one active visit**.
- **Appointment check-in opens an outpatient visit automatically**, linked to that appointment. A second check-in on the same day reuses the active visit.
- Walk-ins, emergencies and admissions are opened with `POST /visits`.
- Cancelling a checked-in appointment checks out the visit it opened.
- **Completing a consultation does not check the patient out by default.** Patients often go on to the lab or pharmacy. An admin can change this with the setting `visits.auto_checkout_on_completion`. It applies to outpatient visits only; inpatient stays always need an explicit checkout.
- `visit_no` is `V-000123`.

| `type` | Use |
|---|---|
| `outpatient` | Clinic visit (auto-created at check-in) |
| `inpatient` | Admission. Set `location` to the ward/bed |
| `emergency` | Emergency department |

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/visits` | `visits.view` |
| POST | `/api/v1/visits` | `visits.open` |
| GET | `/api/v1/visits/{id}` | `visits.view` |
| PATCH | `/api/v1/visits/{id}` | `visits.update` |
| POST | `/api/v1/visits/{id}/checkout` | `visits.checkout` |
| GET | `/api/v1/patients/{id}/visits` | `visits.view` |

Defaults:
- **receptionist:** view, open, checkout
- **nurse:** view, open, update, checkout
- **doctor:** view, update
- **hospital admin:** all

Settings group `visits` (see [settings.md](settings.md)):
- `auto_checkout_on_completion` (default `false`). Even when it's on, the visit stays open while the patient has open lab orders, open prescriptions or a bill that blocks checkout.
- `stale_after_hours` (default `12`). Outpatient visits still open after this many hours show under `?stale=1`, usually patients who left without being checked out.

## Visit object

```json
{
  "id": "01jh...",
  "visit_no": "V-000042",
  "type": "inpatient",
  "status": "active",
  "patient": { "id": "01jd...", "patient_no": "GNH-000123", "full_name": "Wanjiku Kamau", "gender": "female", "age": 36, "phone": "254712345678" },
  "appointment": { "id": "01je...", "reference": "APT-7K3QX9", "start_at": "2026-11-30T09:00:00+03:00", "status": "checked_in" },
  "department": { "slug": "general-opd", "name": "General OPD" },
  "practitioner": { "id": "01jdy...", "name": "Dr. Asha Kaur" },
  "location": "Ward 3, Bed 12",
  "notes": null,
  "opened_at": "2026-11-30T08:50:00+03:00",
  "opened_by": { "name": "Front Desk" },
  "closed_at": null,
  "closed_by": null,
  "checkout_reason": null,
  "duration_minutes": 95,
  "active_tags": [ { "id": "01jk...", "code": "GNH-TAG-000123", "has_rfid": true } ],
  "allowed_actions": ["update", "checkout"]
}
```

- `appointment` is `null` for walk-ins and admissions.
- `status` is `active` or `checked_out`.
- `active_tags` is described in [patient-tags.md](patient-tags.md).

## GET `/api/v1/visits`

| Query | Description |
|---|---|
| `status` | `active` \| `checked_out` |
| `type` | `outpatient` \| `inpatient` \| `emergency` |
| `department` | slug |
| `q` | Patient name/phone/patient number, or `visit_no` |
| `stale=1` | Outpatient visits open longer than `stale_after_hours` |
| `per_page` | ≤100 |

Newest first. "Who's in the hospital right now?" is `?status=active`.

## POST `/api/v1/visits`

| Field | Rules |
|---|---|
| `patient_id` | required, patient ULID |
| `type` | required `outpatient` \| `inpatient` \| `emergency` |
| `department` | optional slug |
| `practitioner` | optional ULID |
| `location` | optional ≤150, e.g. "Ward 3, Bed 12" |
| `notes` | optional ≤2000 |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/visits \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"patient_id":"01jd...","type":"inpatient","department":"maternity-anc","location":"Maternity Ward, Bed 4"}'
```

- **201** `"Visit opened."`
- If the patient already has an active visit you get **200** `"This patient already has an active visit."` with that visit, and no duplicate is created.

## PATCH `/api/v1/visits/{id}`

Change `type`, `location` or `notes`, e.g. move a patient to another bed. A checked-out visit returns **422** `"A checked-out visit cannot be changed."`.

## POST `/api/v1/visits/{id}/checkout`

> At reception, scan the patient's card instead: [reception-checkout.md](reception-checkout.md) (`POST /visits/checkout/scan`). It previews what's still open, then checks out and unpairs the card.

Body: `reason?` (≤500), e.g. "Discharged home". Closes the visit and **releases all tags paired to it**.
- **200** `"Patient checked out."`
- **422** `"This visit is already checked out."`
- **422** `"This visit has an unpaid bill of KES 1,250. Collect payment or waive it before checkout."` when pharmacy billing and `pharmacy.block_checkout_with_balance` are on (see [billing.md](billing.md))

Opening and checkout are written to the audit log (`visit_opened`, `visit_checked_out`).

Each visit also carries a `triage` block (status, priority, score, flags, chief complaint) and `latest_vitals`. See [triage.md](triage.md).
