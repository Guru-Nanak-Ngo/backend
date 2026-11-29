# Guru Nanak HMS — API Documentation

Backend API for the Guru Nanak Hospital Management System. It serves the **React web app** and the **mobile app** through one versioned JSON API.

| Module | Doc |
|---|---|
| Conventions (this page) | envelope, errors, headers, pagination |
| Authentication | [auth.md](auth.md) |
| Users | [users.md](users.md) |
| Roles & permissions (role matrix) | [roles-permissions.md](roles-permissions.md) |
| Audit logs | [audit-logs.md](audit-logs.md) |
| Admin settings (booking rules, fees, M-Pesa credentials) | [settings.md](settings.md) |
| Patients registry | [patients.md](patients.md) |
| Registration at arrival (dedupe → SHA → KYC) | [registration.md](registration.md) |
| SHA lookup (mock) & test IDs | [sha-mock.md](sha-mock.md) |
| Departments, doctors, schedules & availability | [departments-schedules.md](departments-schedules.md) |
| Appointments (staff + patient app) | [appointments.md](appointments.md) |
| Public booking page API | [public-booking.md](public-booking.md) |
| Fees, payments & M-Pesa STK push | [payments-mpesa.md](payments-mpesa.md) |
| Visits (check-in → checkout) | [visits.md](visits.md) |
| Nurse triage & vital signs (NEWS2) | [triage.md](triage.md) |
| Doctor consultations & AI notes (Take Notes app, mic streaming, Claude) | [consultations.md](consultations.md) |
| Laboratory: orders, samples, results | [lab.md](lab.md) |
| Pharmacy: prescriptions, dispensing, drug stock | [pharmacy.md](pharmacy.md) |
| Billing: visit bills and payments | [billing.md](billing.md) |
| Reception checkout by card scan (QR / RFID) | [reception-checkout.md](reception-checkout.md) |
| AI phone agent: access token & booking | [ai-agent.md](ai-agent.md) |
| Patient identification tags (QR / RFID) | [patient-tags.md](patient-tags.md) |

---

## Local setup

```bash
cd backend
composer install
cp .env.example .env            # then set DB_USERNAME / DB_PASSWORD
php artisan key:generate
mysql -u root -p -e "CREATE DATABASE gurunanak_hms CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
php artisan migrate --seed       # creates roles, permissions and demo users
php artisan serve                # http://localhost:8000
php artisan test                 # tests run on in-memory SQLite
```

Environment keys specific to this app:

| Key | Purpose | Default |
|---|---|---|
| `FRONTEND_URL` | React dev origin allowed by CORS | `http://localhost:5173` |
| `CORS_ALLOWED_ORIGINS` | Comma-separated list overriding `FRONTEND_URL` | — |
| `SANCTUM_EXPIRATION` | Token lifetime in minutes | `10080` (7 days) |
| `AUDIT_RETENTION_DAYS` | Enables `audit:prune` (min 365) | empty = never prune |
| `APP_TIMEZONE` | Hospital time zone; all slots and timestamps use it | `Africa/Nairobi` |

## Seed data

`php artisan migrate:fresh --seed` runs `DatabaseSeeder`. **It also runs on every deploy** (`bin/release.sh`), production included, so test logins and test data (staff, patients, clinics, bookings, visits, tags) are always present. Every seeder is idempotent: re-running adds nothing that already exists. Set `SEED_DEMO_DATA=false` on the server when the hospital goes live with real data. After that, only roles and permissions are synced.

> Demo logins are reset to the password `password` on every deploy. Do not use them for real work.

| Seeder | Environments | Creates |
|---|---|---|
| `RolePermissionSeeder` | always | Roles & permissions from `config/rbac.php` (same as `rbac:sync`) |
| `LabCatalogSeeder` | always | Lab test catalogue with parameters and reference ranges |
| `DemoUserSeeder` | demo data on | One login per role, password `password` |
| `TestDataSeeder` | demo data on | 60 active staff across roles, 1 suspended per staff role, 100 patient-app users with linked records, 80 walk-in + 20 online patients, 3 soft-deleted nurses |
| `ClinicSeeder` | demo data on | 8 departments, a practitioner profile + Mon–Fri 08:00–13:00 & 14:00–17:00 / Sat 09:00–13:00 schedule for every doctor, Jamhuri Day closure, sample prices (fees stay **off**) |
| `AppointmentSeeder` | demo data on | 150 appointments over ±14 days in every status, with timelines |
| `RegistrationSeeder` | demo data on | SHA cover for ~60% of registered patients, 15 provisional patients booked today/tomorrow (registration queue), 3 typo duplicates to merge |
| `TriageSeeder` | demo data on | vitals with varied profiles (normal, fever, hypertensive, septic) for patients in the hospital, some triaged and some waiting, plus 6 patients checked in today for the doctor queue |
| `ConsultationSeeder` | demo data on | 5 signed consultations with transcripts and notes, 1 draft awaiting review, and a live session (awaiting consent) for `doctor@gurunanak.test` to join from the Take Notes app |
| `DrugCatalogSeeder` | demo data on | 30 common OPD drugs with KES prices and stock (a few low or out of stock). Never overwrites later price or stock changes |
| `PrescriptionSeeder` | demo data on | Pharmacy queue on patients wearing a card: 2 pending, 1 awaiting payment (open bill), 2 dispensed (one with a paid bill), 1 partly dispensed. The dispensed patients can be scanned out at reception |
| `LabOrderSeeder` | demo data on | Lab orders for patients in the hospital: awaiting collection, awaiting results, and completed (including critical values) |
| `VisitAndTagSeeder` | demo data on | 200 wristband tags (30 with RFID), 12 patients currently in hospital wearing tags (outpatient, ward, casualty), past visits with released tags, 2 lost tags |

Demo logins (all with password `password`):

| Email | Role |
|---|---|
| `super.admin@gurunanak.test` | super_admin |
| `hospital.admin@gurunanak.test` | hospital_admin |
| `doctor@gurunanak.test` | doctor |
| `nurse@gurunanak.test` | nurse |
| `receptionist@gurunanak.test` | receptionist |
| `pharmacist@gurunanak.test` | pharmacist |
| `lab.technician@gurunanak.test` | lab_technician |
| `accountant@gurunanak.test` | accountant |
| `patient@gurunanak.test` | patient |

Run a single seeder with `php artisan db:seed --class=TestDataSeeder`. To change the volumes, edit the constants at the top of `database/seeders/TestDataSeeder.php`. In tests, prefer the factory states: `User::factory()->staff()->withRole('doctor')->create()`, `->suspended()`.

## Deployment (Procfile & release script)

`.buildpacks` pins the **PHP buildpack**. Without it, Dokku detects Node from `package.json` and the release fails with `php: command not found`.

`Procfile` defines the process types. It works on Heroku-style platforms such as Heroku, Dokku and Render, using the PHP buildpack:

| Process | Command | Purpose |
|---|---|---|
| `release` | `bash bin/release.sh` | Runs once per deploy, before the new code takes traffic |
| `web` | `vendor/bin/heroku-php-apache2 public/` | HTTP API |

Queue `worker` and `scheduler` processes will be added once a feature needs background jobs or scheduled tasks.

`bin/release.sh` is idempotent and stops at the first failing step. In order, it:

1. Fails fast if `APP_KEY` is missing
2. Runs `migrate --force`
3. Runs `rbac:sync`, applying `config/rbac.php` to roles and permissions
4. Runs `db:seed --force`: roles always, and demo/test data unless `SEED_DEMO_DATA=false`. Idempotent
5. Runs `storage:link`
6. Caches config, routes, views and events (`optimize`)
7. Runs `queue:restart`, so workers pick up the new code

Run it locally with `bash bin/release.sh`, then `php artisan optimize:clear` before developing again.

## Base URL & versioning

```
https://nanak-api.techlup.co.ke/api
```

Every endpoint is versioned under `/v1`, so the full prefix is **`https://nanak-api.techlup.co.ke/api/v1`**. All examples in these docs use it. Breaking changes will ship as `/api/v2`, and `v1` will keep working.

| Environment | Base URL |
|---|---|
| Production | `https://nanak-api.techlup.co.ke/api/v1` |
| Local | `http://localhost:8000/api/v1` |

Clients should read the base URL from config, e.g. `VITE_API_BASE_URL` in React, or the app config / `.env` on mobile.

## Required headers

| Header | Value | Notes |
|---|---|---|
| `Accept` | `application/json` | Recommended. The API forces JSON responses on every `/api/*` route even without it. |
| `Content-Type` | `application/json` | For requests with a body. |
| `Authorization` | `Bearer <token>` | Every endpoint except login/status. See [auth.md](auth.md). |
| `X-Request-Id` | optional, 8–64 chars `[A-Za-z0-9-_]` | Correlation id. If omitted the server generates a ULID. Always echoed back in the response and stored on audit log rows, so quote it when reporting a bug. |

## Response envelope

Every response, success or error, has the same shape:

```json
{
  "success": true,
  "message": "OK",
  "data": { },
  "meta": { },
  "errors": null
}
```

| Field | Type | Description |
|---|---|---|
| `success` | bool | `true` for 2xx, otherwise `false` |
| `message` | string | Human-readable summary, safe to show in a toast |
| `data` | object \| array \| null | The payload |
| `meta` | object | Extra info, e.g. `pagination` |
| `errors` | object \| null | Field errors on `422`, otherwise `null` |

### Pagination

List endpoints accept `?page=` and `?per_page=` (max 100) and return:

```json
"meta": {
  "pagination": { "current_page": 1, "per_page": 15, "total": 42, "last_page": 3 }
}
```

### Errors

| Status | When | `message` |
|---|---|---|
| 401 | Missing / invalid / revoked token | `Unauthenticated.` |
| 403 | Authenticated but lacking a permission | `You do not have permission to perform this action.` |
| 404 | Unknown route or record | `Resource not found.` |
| 405 | Wrong HTTP method | `Method not allowed.` |
| 422 | Validation failed | `The given data was invalid.` + `errors` |
| 429 | Rate limit hit | `Too many requests. Please slow down.` |
| 500 | Unexpected failure | `Server error.` (details hidden outside debug) |

Validation error example:

```json
{
  "success": false,
  "message": "The given data was invalid.",
  "data": null,
  "meta": {},
  "errors": { "email": ["The email field is required."] }
}
```

## Health check

### `GET /api/v1/status`

Public. Confirms the API is reachable.

```bash
curl -H "Accept: application/json" https://nanak-api.techlup.co.ke/api/v1/status
```

```json
{
  "success": true,
  "message": "OK",
  "data": { "name": "Guru Nanak HMS", "version": "v1", "time": "2026-11-28T19:30:00+00:00" },
  "meta": {},
  "errors": null
}
```

## IDs

Records are exposed by **ULID** (`"id": "01jd..."`, 26 lowercase characters), never by database auto-increment id. Use the ULID in URLs, e.g. `/api/v1/users/01jd...`. Roles are addressed by name (`/api/v1/roles/doctor`).
