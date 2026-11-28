# Patient Registration (KYC at arrival)

Every booking (public page, patient app or staff) creates a patient record with minimal details. That record is **`provisional`**. When the patient arrives, reception **registers** them before check-in:

```mermaid
flowchart TD
    A[Patient arrives] --> Q[Registration queue]
    Q --> S{1. Search existing records}
    S -- match found --> M[Merge provisional record into existing patient]
    S -- no match --> SHA{2. SHA lookup: ID type + number}
    SHA -- OTP sent to member's phone --> V[Enter OTP]
    V -- verified --> R1[Register with SHA data + coverage]
    SHA -- not on SHA / SHA down --> K[3. Manual KYC form]
    K --> R2[Register manually]
    M --> C[Check in]
    R1 --> C
    R2 --> C
```

- `registration_status` is `provisional` or `registered`. It appears on the patient object and on `appointment.patient`.
- **Check-in is blocked until the patient is registered**: 422 `"Complete the patient's registration before check-in."`. An admin can switch this off.
- Appointments show `register` in `allowed_actions` while the patient is provisional, and `check_in` only appears once registration is done.
- Existing records were backfilled. Online-booking patients became `provisional`. Staff, walk-in and app patients became `registered`.

Settings group `registration` (see [settings.md](settings.md)):

| Key | Default | Meaning |
|---|---|---|
| `require_before_check_in` | `true` | Block check-in for provisional patients |
| `require_identification_for_adults` | `true` | Manual KYC requires an ID document for adults |
| `adult_age` | `18` | From which age identification is required |

Permissions: `patients.register` (receptionist, nurse, admins) and `patients.merge` (receptionist, admins).

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/registration/queue` | `patients.register` |
| POST | `/api/v1/registration/search` | `patients.register` |
| POST | `/api/v1/registration/sha/consent` | `patients.register` (10/min) |
| POST | `/api/v1/registration/sha/verify` | `patients.register` (10/min) |
| POST | `/api/v1/patients/{id}/register` | `patients.register` |
| POST | `/api/v1/patients/{id}/merge` | `patients.merge` |
| POST | `/api/v1/patients` with `complete_registration: true` | `patients.create` + `patients.register` |

---

## GET `/registration/queue?date=YYYY-MM-DD`

Upcoming appointments for the day (default today) whose patient is still provisional, in time order. The response is a list of [appointment objects](appointments.md), with `meta.count`. Use it as reception's "to register" list.

## Step 1: POST `/registration/search`

| Field | Notes |
|---|---|
| `patient_id` | The provisional patient. Their details fill in any criteria you don't send, and the patient itself is excluded from results |
| `first_name`, `last_name`, `phone`, `date_of_birth`, `identification_type`, `identification_number` | Any of these. At least one of phone, DOB or ID number is needed (**422** otherwise) |

Matching rules:

| Rule | Score |
|---|---|
| Same identification number | 100 |
| Same name and date of birth | 80 |
| Same phone number and date of birth | 75 |
| Similar name (≤2 typos in first and last name) and same date of birth | 55 |
| Same phone number and first name | 50 |

The highest rule wins, plus 5 for each extra rule that matches (capped at 100). Matches scoring below 50 are dropped, and at most 10 are returned. Merged and archived records are never suggested.

```json
{
  "message": "2 possible match(es) found.",
  "data": [
    { "patient": { "id": "01jd...", "patient_no": "GNH-000042", "full_name": "Amina Odhiambo", "registration_status": "registered", "...": "..." },
      "match_score": 100,
      "reasons": ["Same identification number", "Similar name and same date of birth"] }
  ]
}
```

If staff confirm a match with the patient, **merge** (below). If there's no match, continue to SHA.

## Step 2: SHA lookup

### POST `/registration/sha/consent`

Body: `identification_type` (`national_id` | `birth_certificate` | `alien_id` | `refugee_id` | `passport`), `identification_number`, and optionally `patient_id`.

- If **another patient on file** already has this ID, no SHA call is made. The response is `data.existing_patient` and the message *"This National ID already belongs to GNH-000042. Merge instead of registering again."*
- Otherwise SHA sends an OTP to the member's registered phone:

```json
{ "message": "SHA sent a verification code to 2547•••••791. Ask the patient for it.",
  "data": { "request_id": "01jm...", "masked_phone": "2547•••••791", "expires_at": "2026-11-30T08:05:00+03:00" } }
```

| Status | Message |
|---|---|
| 404 | `No SHA member was found with this National ID. Register the patient manually.` |
| 503 | `SHA is unreachable right now. Register the patient manually and verify SHA later.` |

### POST `/registration/sha/verify`

Body: `request_id`, `otp`. The code is valid for 5 minutes, with 3 attempts.

```json
{
  "message": "SHA member verified. Review the details and complete registration.",
  "data": {
    "request_id": "01jm...",
    "member": {
      "cr_number": "CR0123456789",
      "first_name": "Wanjiku", "middle_name": "Grace", "last_name": "Kamau",
      "gender": "female", "date_of_birth": "1988-03-14", "phone": "254713649791",
      "identification": { "type": "national_id", "number": "12345678" },
      "county": "Kiambu", "sub_county": "Ruiru",
      "membership": { "status": "active", "scheme": "SHIF", "member_type": "principal", "registered_on": "2025-02-11" }
    },
    "valid_until": "2026-11-30T08:32:00+03:00"
  }
}
```

Show this to the patient for confirmation. **Nothing is saved yet.** Errors are 422 with `Incorrect code. 2 attempt(s) left.`, `Too many incorrect codes. Start the lookup again.` or `This SHA verification has expired. Start the lookup again.`

Every lookup and verification is audited (`sha_lookup`, `sha_verified`), with the ID number masked to its last 4 digits.

## Step 3: POST `/patients/{id}/register`

| Field | Manual | SHA |
|---|---|---|
| `method` | `manual` | `sha` |
| `sha_request_id` | — | **required**, from verify (valid 30 minutes, single use) |
| `first_name`, `last_name`, `gender`, `date_of_birth` | **required** | taken from SHA (form values ignored) |
| `identification_type` + `identification_number` | required for adults ≥ `adult_age`; minors may skip | taken from SHA |
| `phone` | **required** | optional. Defaults to the patient's existing phone |
| `county` | **required** | from SHA (`sub_county` too) |
| `next_of_kin_name`, `next_of_kin_phone` | **required** | **required** |
| `other_names`, `email`, `nationality`, `address`, `sub_county`, `occupation`, `marital_status` (`single`/`married`/`divorced`/`widowed`/`separated`), `next_of_kin_relationship` | optional | optional |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/patients/01jd.../register \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"method":"sha","sha_request_id":"01jm...","next_of_kin_name":"Peter Kamau","next_of_kin_phone":"0722000111","next_of_kin_relationship":"Spouse"}'
```

**200** `"Patient GNH-000123 registered."` returns the patient with `registration_status: registered`. With SHA, it also includes `coverages: [{"provider":"sha","member_number":"CR...","status":"active","scheme":"SHIF",...}]`.

| Status | Message |
|---|---|
| 409 | `Patient GNH-000042 is already registered with this identification. Merge this record into it instead.` |
| 422 | `Patients aged 18 and over must provide an identification document.` (field `identification_number`) |
| 422 | `The SHA verification has expired or was not completed. Verify the patient on SHA again.` |
| 422 | `This patient is already registered. Use the patient profile to update details.` |

### Walk-ins in one step

`POST /patients` with the KYC fields plus `"complete_registration": true` creates the patient and registers them in one call. Without the flag, a new patient is created `provisional` (`"Patient record created. Complete registration (KYC) before check-in."`).

## POST `/patients/{id}/merge`

Body: `into_patient_id`. Merges a **provisional** duplicate into the patient's existing record in one transaction:
- Moves appointments, visits, tag pairings, payments and SHA coverage to the target. The target keeps its own coverage if it already has one.
- Copies contact details the target is missing: email, address, next of kin, county, sub-county, occupation. It also links the app account if the target has none.
- Archives (soft-deletes) the duplicate with `merged_into` pointing at the target.
- Writes `patient_merged` audit entries on both records.

**200** `"Record merged into GNH-000042."` returns the target patient.

| Status | Message |
|---|---|
| 422 | `Only provisional records can be merged into another patient.` |
| 422 | `A patient cannot be merged into itself.` |
| 422 | `The target record is archived. Choose the patient's active record.` |
| 409 | `Both records have an active visit. Check one of them out before merging.` |

## Reception screen (suggested)

1. The queue shows patients due today, with a **Register** button.
2. Open the patient and run **search**. If there are matches, show them side by side with **This is the same person → Merge**.
3. If there's no match, go to **Verify with SHA**: ID type + number → "Code sent to 2547•••••791" → enter the OTP → show the SHA details for the patient to confirm.
4. Collect next of kin, then **Register**. If SHA isn't available or the patient isn't registered with SHA, fill in the manual KYC form.
5. **Check in**, which opens the visit, then **Pair wristband** (see [patient-tags.md](patient-tags.md)).
