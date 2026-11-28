# Users (Staff & Patient Accounts)

Every endpoint requires `Authorization: Bearer <token>`. Users are addressed by their ULID, `data.id`.

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/users` | `users.view` |
| POST | `/api/v1/users` | `users.create` (+ role rules) |
| GET | `/api/v1/users/{id}` | `users.view` |
| PUT/PATCH | `/api/v1/users/{id}` | `users.update` |
| DELETE | `/api/v1/users/{id}` | `users.delete` |
| PATCH | `/api/v1/users/{id}/status` | `users.suspend` |
| PUT | `/api/v1/users/{id}/roles` | `users.assign_roles` |

**Protection rules** (they apply to every endpoint here):

- Only a `super_admin` can modify, suspend, delete or re-role a `super_admin` user, or give the `super_admin` role to anyone. Anyone else gets `403`.
- You can't delete your own account or change your own status or roles. These attempts return `422`.

## User object

```json
{
  "id": "01JDQ5W8M3X1Y7Z2K9P4R6T0VB",
  "name": "Dr. Harpreet Singh",
  "email": "harpreet@gurunanak.test",
  "phone": "+919811111111",
  "employee_no": "EMP-0100",
  "status": "active",
  "roles": ["doctor"],
  "last_login_at": "2026-11-28T19:30:00+00:00",
  "created_at": "2026-11-28T10:00:00+00:00",
  "updated_at": "2026-11-28T10:00:00+00:00"
}
```

`status` is `active` or `suspended`.

---

## GET `/api/v1/users`

| Query | Type | Description |
|---|---|---|
| `search` | string ≤100 | Matches name, email, phone, employee_no (case-insensitive contains) |
| `role` | string | Role key, e.g. `doctor` |
| `status` | `active` \| `suspended` | |
| `sort` | `name` \| `email` \| `created_at` \| `last_login_at` | Default `created_at` |
| `direction` | `asc` \| `desc` | Default `desc` |
| `per_page` | 1–100 | Default 15 |
| `page` | int | |

```bash
curl "https://nanak-api.techlup.co.ke/api/v1/users?role=nurse&status=active&sort=name&direction=asc" \
  -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
```

```json
{
  "success": true,
  "message": "OK",
  "data": [ { "id": "01JD...", "name": "Gurpreet Kaur", "roles": ["nurse"], "...": "..." } ],
  "meta": { "pagination": { "current_page": 1, "per_page": 15, "total": 1, "last_page": 1 } },
  "errors": null
}
```

Any other `sort` value returns `422` with `errors.sort: ["The selected sort is invalid."]`.

## POST `/api/v1/users`

| Field | Type | Rules |
|---|---|---|
| `name` | string | required, ≤255 |
| `email` | string | required, email, unique |
| `phone` | string | optional, ≤30 |
| `employee_no` | string | optional, unique, ≤50 |
| `password` | string | required, confirmed, follows the password policy (see [auth.md](auth.md)) |
| `password_confirmation` | string | required |
| `status` | `active` \| `suspended` | optional, default `active` |
| `roles` | string[] | required, ≥1 existing role key |

Any other fields are ignored.

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/users \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"name":"Dr. Harpreet Singh","email":"harpreet@gurunanak.test","phone":"+919811111111","employee_no":"EMP-0100","password":"Secret123","password_confirmation":"Secret123","roles":["doctor"]}'
```

**201 Created:** `message: "User created."`, with the user object in `data`.

| Status | Cause |
|---|---|
| 403 | Missing `users.create`, or a non-super admin assigning `super_admin` |
| 422 | Validation, e.g. `errors.email: ["The email has already been taken."]`, `errors["roles.0"]: ["The selected roles.0 is invalid."]` |

## GET `/api/v1/users/{id}`

Returns the user object. An unknown ULID returns `404`, and so does a numeric database id.

## PUT/PATCH `/api/v1/users/{id}`

Partial update. Send only the fields you want to change: `name`, `email`, `phone`, `employee_no`, `password` (+ `password_confirmation`).

- Changing `password` (an admin reset) **logs the user out of all devices**.
- `status` and `roles` sent here are ignored. They have dedicated endpoints.

**200:** `message: "User updated."` Returns `403` for a super admin target, `422` on validation errors.

## DELETE `/api/v1/users/{id}`

Soft delete: the record is kept for audit, the user can no longer log in, and all tokens are revoked.

**200:** `message: "User deleted."` · **422:** `"You cannot delete your own account."` · **403:** super admin target.

## PATCH `/api/v1/users/{id}/status`

| Field | Type | Rules |
|---|---|---|
| `status` | `active` \| `suspended` | required |
| `reason` | string | optional, ≤500. Saved in the audit log |

Suspending **revokes every token immediately**, so the user's web and mobile sessions end on their next request.

```bash
curl -X PATCH https://nanak-api.techlup.co.ke/api/v1/users/01JD.../status \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"status":"suspended","reason":"Contract ended"}'
```

**200:** `message: "User suspended."` / `"User active."` · **422:** invalid status or own account · **403:** no permission or super admin target.

## PUT `/api/v1/users/{id}/roles`

Replaces the user's roles. `[]` removes them all. The change takes effect on the user's next request, and clients should re-fetch `/auth/me`.

| Field | Type | Rules |
|---|---|---|
| `roles` | string[] | present, each an existing role key |

```bash
curl -X PUT https://nanak-api.techlup.co.ke/api/v1/users/01JD.../roles \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"roles":["doctor","receptionist"]}'
```

**200:** `message: "Roles updated."` · **403:** granting or removing `super_admin` as a non-super admin · **422:** unknown role, missing `roles`, or own account.
