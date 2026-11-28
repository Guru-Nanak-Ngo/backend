# Guru Nanak HMS — API Documentation

Backend API for the Guru Nanak Hospital Management System. It serves the **React web app** and the **mobile app** through one versioned JSON API.

| Module | Doc |
|---|---|
| Conventions (this page) | envelope, errors, headers, pagination |
| Authentication | [auth.md](auth.md) |
| Users | [users.md](users.md) |
| Roles & permissions (role matrix) | [roles-permissions.md](roles-permissions.md) |
| Audit logs | [audit-logs.md](audit-logs.md) |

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

## Base URL & versioning

```
http://localhost:8000/api/v1
```

All endpoints live under `/api/v1`. Breaking changes will ship as `/api/v2`; `v1` keeps working.

## Required headers

| Header | Value | Notes |
|---|---|---|
| `Accept` | `application/json` | Always send it. Guarantees JSON errors. |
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
curl -H "Accept: application/json" http://localhost:8000/api/v1/status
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

Records are exposed by **ULID** (`"id": "01JD..."`), never by database auto-increment id. Use the ULID in URLs, e.g. `/api/v1/users/01JD...`.
