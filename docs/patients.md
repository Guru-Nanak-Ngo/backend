# Patients (Registry)

The hospital's patient register. A patient record exists whether or not the person has an app account. Walk-ins and public bookers have no account. Patient-app users have their record linked to their user.

- **Hospital number:** `patient_no`, e.g. `GNH-000123`, assigned automatically.
- **Phone numbers** are stored in M-Pesa format, `2547XXXXXXXX`. Send them in any common Kenyan format (`0712 345 678`, `+254712345678`, `712345678`), and only Kenyan mobile numbers are accepted.
- **Duplicate guard:** registering the same **first name + phone + date of birth** twice returns `409` with the existing patient. Siblings sharing a parent's phone are fine, because their first name or DOB differs.
- **Identification:** `identification_type` (`national_id` | `birth_certificate` | `alien_id` | `refugee_id` | `passport`) with `identification_number`. The number is stored as `[redacted]` in audit logs. The legacy `national_id` field is still accepted, and returned when the type is a National ID.
- **Registration status:** `provisional` (created by a booking) or `registered` (full KYC done). See [registration.md](registration.md), which also covers merging duplicates and SHA lookup.

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/patients` | `patients.view` |
| POST | `/api/v1/patients` | `patients.create` |
| GET | `/api/v1/patients/{id}` | `patients.view`, or `patients.view_own` for your own record |
| PUT/PATCH | `/api/v1/patients/{id}` | `patients.update` |
| DELETE | `/api/v1/patients/{id}` | `patients.delete` (archive / soft delete) |
| GET | `/api/v1/me/patient` | Patient app: my record |
| PATCH | `/api/v1/me/patient` | Patient app: update my contact details (`patients.update_own`) |

Who has what by default: doctors, nurses and receptionists can view, register and update patients. Pharmacists, lab technicians and accountants can view. Only admins can archive. See [roles-permissions.md](roles-permissions.md).

## Patient object

```json
{
  "id": "01jdx2m4k6p8r0t2v4w6y8z0a2",
  "patient_no": "GNH-000123",
  "first_name": "Wanjiku",
  "last_name": "Kamau",
  "other_names": null,
  "full_name": "Wanjiku Kamau",
  "gender": "female",
  "date_of_birth": "1990-04-12",
  "age": 36,
  "phone": "254712345678",
  "email": "wanjiku@example.com",
  "identification": { "type": "national_id", "number": "28765432" },
  "national_id": "28765432",
  "nationality": "KE",
  "address": "Nakuru",
  "county": "Nakuru",
  "sub_county": "Naivasha",
  "occupation": "Teacher",
  "marital_status": "married",
  "next_of_kin": { "name": "Peter Kamau", "phone": "254722000111", "relationship": "Spouse" },
  "source": "staff",
  "has_portal_account": false,
  "registration_status": "registered",
  "registered_at": "2026-11-28T10:05:00+03:00",
  "coverages": [ { "provider": "sha", "member_number": "CR0123456789", "status": "active", "scheme": "SHIF", "member_type": "principal", "source": "sha_lookup", "verified_at": "..." } ],
  "created_at": "2026-11-28T10:00:00+03:00",
  "updated_at": "2026-11-28T10:00:00+03:00"
}
```

`source` is one of `staff`, `walk_in`, `public` (booked online) or `patient_app`.

---

## GET `/api/v1/patients`

| Query | Description |
|---|---|
| `q` | Searches first/last/other names, phone (in any format), `patient_no`, or an exact national ID |
| `gender` | `male` \| `female` \| `other` |
| `source` | `staff` \| `walk_in` \| `public` \| `patient_app` |
| `sort` | `created_at` (default) \| `last_name` \| `first_name` \| `patient_no` \| `date_of_birth` |
| `direction` | `asc` \| `desc` (default) |
| `per_page`, `page` | max 100 |

```bash
curl "https://nanak-api.techlup.co.ke/api/v1/patients?q=0712345678" \
  -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
```

## POST `/api/v1/patients`

| Field | Rules |
|---|---|
| `first_name`, `last_name` | required, ≤80 |
| `other_names` | optional |
| `gender` | `male` \| `female` \| `other` |
| `date_of_birth` | date, not in the future. Strongly recommended, since the duplicate check needs it |
| `phone` | required, Kenyan mobile |
| `email` | optional email |
| `identification_type` + `identification_number` | optional here, required to register adults (or legacy `national_id`) |
| `nationality` (2-letter), `county`, `sub_county`, `occupation`, `marital_status` | optional |
| `complete_registration` | `true` = validate full KYC and register now (walk-ins) |
| `address` | optional ≤500 |
| `next_of_kin_name`, `next_of_kin_phone` (Kenyan mobile), `next_of_kin_relationship` | optional |
| `source` | `staff` (default) or `walk_in` |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/patients \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"first_name":"Wanjiku","last_name":"Kamau","gender":"female","date_of_birth":"1990-04-12","phone":"0712 345 678"}'
```

**201:** the patient object in `data`, `provisional` with the message `"Patient record created. Complete registration (KYC) before check-in."`. With `complete_registration: true` it's registered, with the message `"Patient GNH-000123 registered."`.

**409 Duplicate**

```json
{
  "success": false,
  "message": "A patient with the same first name, phone and date of birth is already registered.",
  "data": null,
  "meta": {},
  "errors": { "existing_patient_id": ["01jdx2..."], "existing_patient_no": ["GNH-000123"] }
}
```

Show "This patient already exists – open record?" in the UI using `existing_patient_id`.

**422 example:** `errors.phone: ["The phone must be a valid Kenyan mobile number, e.g. 0712345678."]`

## PUT/PATCH `/api/v1/patients/{id}`

Partial update. Send any fields from the POST table. Changes are audited; see the record's history at `/audit-logs?subject_type=patient&subject_id={id}`.

## DELETE `/api/v1/patients/{id}`

Archives (soft-deletes) the record. **200:** `"Patient record archived."` Only admins can do this.

---

## Patient app

### GET `/api/v1/me/patient`
Returns the signed-in user's linked patient record. If no record is linked, returns **404** `"No patient record is linked to this account."`.

### PATCH `/api/v1/me/patient`
A patient can update **contact details only**: `phone`, `email`, `address` and the `next_of_kin_*` fields. Any name, gender, DOB or ID fields sent are ignored; staff correct those.
