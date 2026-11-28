# Departments, Practitioners, Schedules & Availability

How bookable time is defined:

1. **Department.** A clinic such as General OPD or Dental. `is_public` controls whether it appears on the public booking page.
2. **Practitioner.** A staff user (doctor, clinical officer, physio…) attached to a department. `accepts_online_booking` controls whether patients can book them online.
3. **Weekly schedule.** Working windows per weekday, e.g. *Mon 08:00–13:00, 30-min slots, capacity 1*.
4. **Schedule exceptions.** Leave, blocked time, extra clinics, and hospital-wide holidays.
5. **Availability.** Open slots computed from the above, minus slots already taken by appointments.

All times are **Africa/Nairobi** (`+03:00`). Weekdays use `0 = Sunday … 6 = Saturday`.

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/departments` | `departments.view` |
| POST | `/api/v1/departments` | `departments.manage` |
| GET/PUT/DELETE | `/api/v1/departments/{slug}` | view / manage |
| GET | `/api/v1/practitioners` | `departments.view` |
| POST | `/api/v1/practitioners` | `departments.manage` |
| GET/PUT | `/api/v1/practitioners/{id}` | view / manage |
| GET | `/api/v1/practitioners/{id}/schedules` | `schedules.view` |
| POST | `/api/v1/practitioners/{id}/schedules` | `schedules.manage`, or `schedules.manage_own` for your own profile |
| PUT/DELETE | `/api/v1/schedules/{id}` | same as above |
| GET | `/api/v1/schedule-exceptions` | `schedules.view` |
| POST | `/api/v1/schedule-exceptions` | manage / manage_own. Hospital-wide closures need `schedules.manage` |
| DELETE | `/api/v1/schedule-exceptions/{id}` | same |
| GET | `/api/v1/availability` | `schedules.view` |

Defaults: admins manage everything. **Doctors manage their own hours and leave.** All other staff (except patients) can view.

---

## Departments

```json
{ "slug": "general-opd", "name": "General OPD", "description": "Outpatient consultations", "is_active": true, "is_public": true, "default_slot_minutes": 30, "sort_order": 1, "practitioners_count": 6 }
```

**POST `/api/v1/departments`**

| Field | Rules |
|---|---|
| `name` | required ≤100 |
| `slug` | optional, auto-generated from the name, unique, `a-z0-9-_` |
| `description` | ≤1000 |
| `is_active`, `is_public` | bool, default true |
| `default_slot_minutes` | 5–240. Used when a schedule doesn't set its own slot length |
| `sort_order` | int, display order |

**DELETE** only works while the department has no practitioners. Otherwise you get **422** `"This department has practitioners. Deactivate it instead (is_active: false)."`. `GET /departments?active_only=1` hides inactive departments.

## Practitioners

```json
{
  "id": "01jdy...",
  "name": "Dr. Asha Kaur",
  "title": "Dr.",
  "specialty": "General Practice",
  "bio": "...",
  "accepts_online_booking": true,
  "is_active": true,
  "user": { "id": "01jdq...", "name": "Asha Kaur", "email": "asha@gurunanak.test" },
  "department": { "slug": "general-opd", "name": "General OPD" },
  "schedules": [ { "...": "only on GET /practitioners/{id}" } ]
}
```

**POST `/api/v1/practitioners`**

| Field | Rules |
|---|---|
| `user_id` | required. Staff user ULID, one profile per user |
| `department` | required. Department slug |
| `title`, `specialty`, `bio` | optional |
| `accepts_online_booking`, `is_active` | bool |

Errors (422): `"Only staff accounts can be practitioners."`, `"This user already has a practitioner profile."`

Filters: `GET /practitioners?department=general-opd&active_only=1`. Move a practitioner to another department with `PUT {"department": "dental"}`.

## Weekly schedules

**POST `/api/v1/practitioners/{id}/schedules`**, and **PUT `/api/v1/schedules/{id}`** with the same body.

| Field | Rules |
|---|---|
| `day_of_week` | required 0–6 |
| `start_time`, `end_time` | required `HH:MM`, end after start |
| `slot_minutes` | 5–240. Falls back to the department default, then the `appointments.default_slot_minutes` setting |
| `capacity_per_slot` | 1–50 (default 1). Use more than 1 for clinics that see several patients per slot |
| `effective_from`, `effective_until` | optional dates, e.g. a temporary roster |
| `is_active` | bool |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/practitioners/01jdy.../schedules \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"day_of_week":1,"start_time":"08:00","end_time":"13:00","slot_minutes":30,"capacity_per_slot":1}'
```

```json
{ "id": "01jdz...", "day_of_week": 1, "day_name": "Monday", "start_time": "08:00", "end_time": "13:00", "slot_minutes": 30, "capacity_per_slot": 1, "effective_from": null, "effective_until": null, "is_active": true }
```

A window that overlaps another active window on the same day returns **422** `errors.start_time: ["This overlaps another working window on the same day."]`. Back-to-back windows such as 08:00–12:00 and 12:00–14:00 are fine. Deleting a window doesn't touch appointments that are already booked.

## Schedule exceptions

**POST `/api/v1/schedule-exceptions`**

| Field | Rules |
|---|---|
| `practitioner_id` | Practitioner ULID. **Omit it for a hospital-wide closure** such as a public holiday (`schedules.manage` only) |
| `date` | required, today or later |
| `date_to` | optional. Creates one exception per day in the range (max 1 year) |
| `type` | `unavailable` (leave or blocked time) or `extra_hours` (an extra clinic) |
| `start_time`, `end_time` | `HH:MM`. Omit both for **all day**. Required for `extra_hours` |
| `reason` | ≤255 |

```bash
# Annual leave 14–18 Dec
curl -X POST https://nanak-api.techlup.co.ke/api/v1/schedule-exceptions \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"practitioner_id":"01jdy...","date":"2026-12-14","date_to":"2026-12-18","type":"unavailable","reason":"Annual leave"}'

# Public holiday for everyone
-d '{"date":"2026-12-12","type":"unavailable","reason":"Jamhuri Day"}'

# Saturday extra clinic
-d '{"practitioner_id":"01jdy...","date":"2026-12-05","type":"extra_hours","start_time":"09:00","end_time":"12:00"}'
```

**201:** `"message": "5 schedule exceptions added."` returns the list. `GET /schedule-exceptions?practitioner=01jdy...&from=2026-12-01&to=2026-12-31` lists that practitioner's exceptions plus hospital-wide ones, and defaults to today onwards.

> Adding leave **does not cancel** existing appointments. Check the appointments list for that day and reschedule them.

## Availability (staff)

**GET `/api/v1/availability`**

| Query | Rules |
|---|---|
| `practitioner` | Practitioner ULID, **or** |
| `department` | Department slug ("any doctor") |
| `date_from` | required `YYYY-MM-DD` |
| `date_to` | optional. Range ≤31 days |

Staff see every future open slot. The patient booking-window limits only apply on the public endpoints.

```bash
curl "https://nanak-api.techlup.co.ke/api/v1/availability?department=general-opd&date_from=2026-11-30&date_to=2026-12-01" \
  -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
```

```json
{
  "success": true,
  "data": {
    "timezone": "Africa/Nairobi",
    "days": [
      {
        "date": "2026-11-30",
        "slots": [
          {
            "start": "2026-11-30T08:00:00+03:00",
            "end": "2026-11-30T08:30:00+03:00",
            "remaining": 2,
            "practitioners": [
              { "id": "01jdy...", "name": "Dr. Asha Kaur", "remaining": 1 },
              { "id": "01jdw...", "name": "Dr. John Mwangi", "remaining": 1 }
            ]
          }
        ]
      }
    ]
  }
}
```

Only slots with `remaining > 0` are returned. Days with no open slots are left out.

### How slots are calculated
1. Take the weekly windows for that weekday that are in effect on the date.
2. Add `extra_hours` windows, which use the department's default slot length and capacity 1.
3. Remove the whole day if there's all-day leave or a hospital-wide closure. Remove the slots that overlap partial blocks.
4. Cut each window into slots. A partial slot at the end of a window isn't offered.
5. Subtract appointments that hold the slot.
6. **Patients only:** drop slots sooner than `min_lead_minutes` or more than `max_days_ahead` away (see [settings.md](settings.md)).
