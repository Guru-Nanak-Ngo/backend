# Authentication

The API uses **Laravel Sanctum personal access tokens** for both the React web app and the mobile app. Each login creates one token per device. Every request after that sends:

```
Authorization: Bearer <token>
Accept: application/json
```

- Tokens expire after `SANCTUM_EXPIRATION` minutes (default **10080 = 7 days**). An expired token returns `401`, so the client should send the user back to the login screen.
- **Web (React):** keep the token in memory plus `sessionStorage`. Avoid `localStorage` on shared hospital workstations.
- **Mobile:** keep it in the OS secure store (Keychain / Android Keystore).
- Build menus and screens from the `permissions` array returned by login and `/auth/me`. The server still enforces every permission, so the client-side checks only affect the UI. See [roles-permissions.md](roles-permissions.md).

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/api/v1/auth/login` | public, 5/min | Get a token |
| GET | `/api/v1/auth/me` | token | Current user, roles, permissions |
| POST | `/api/v1/auth/logout` | token | Revoke this device's token |
| POST | `/api/v1/auth/logout-all` | token | Revoke all devices |
| POST | `/api/v1/auth/change-password` | token | Change password, log out other devices |

---

## POST `/api/v1/auth/login`

Rate limit: **5 attempts per minute** per email + IP. After that the endpoint returns `429`.

| Field | Type | Rules | Example |
|---|---|---|---|
| `email` | string | required, email | `doctor@gurunanak.test` |
| `password` | string | required | `password` |
| `device_name` | string | required, max 100. Shown in the session list, e.g. "Chrome on Reception PC" or "Pixel 9" | `Pixel 9` |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/auth/login \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"doctor@gurunanak.test","password":"password","device_name":"Pixel 9"}'
```

**200 OK**

```json
{
  "success": true,
  "message": "Logged in successfully.",
  "data": {
    "token": "3|q8Zl0x...",
    "token_type": "Bearer",
    "expires_at": "2026-12-05T19:30:00+00:00",
    "user": {
      "id": "01JDQ5W8M3X1Y7Z2K9P4R6T0VB",
      "name": "Dr. Asha Kaur",
      "email": "doctor@gurunanak.test",
      "phone": "+919800000003",
      "employee_no": "EMP-0003",
      "status": "active",
      "roles": ["doctor"],
      "last_login_at": "2026-11-28T19:30:00+00:00",
      "created_at": "2026-11-28T10:00:00+00:00",
      "updated_at": "2026-11-28T10:00:00+00:00"
    },
    "roles": ["doctor"],
    "permissions": ["appointments.create", "appointments.view", "patients.view", "..."]
  },
  "meta": {},
  "errors": null
}
```

**Errors**

| Status | Cause | Body |
|---|---|---|
| 422 | Wrong email or password. The message is the same for both, so the endpoint doesn't reveal which emails exist | `errors.email: ["These credentials do not match our records."]` |
| 422 | Missing fields | `errors.<field>: ["The <field> field is required."]` |
| 403 | Account suspended | `message: "Your account is suspended. Contact the hospital administrator."` |
| 429 | Too many attempts | `message: "Too many requests. Please slow down."` |

---

## GET `/api/v1/auth/me`

Returns the same `user`, `roles` and `permissions` as login, without a token. Call it on app start to refresh permissions, since an admin may have changed the user's role.

```bash
curl https://nanak-api.techlup.co.ke/api/v1/auth/me -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
```

Errors: `401` when the token is missing, invalid, revoked or expired.

---

## POST `/api/v1/auth/logout`

Revokes **only the token used for this request**. The user's other devices stay logged in.

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/auth/logout -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
```

```json
{ "success": true, "message": "Logged out successfully.", "data": null, "meta": {}, "errors": null }
```

## POST `/api/v1/auth/logout-all`

Revokes **every** token of the user, including the current one. Use it for "Log out of all devices", or when a phone is lost.

```json
{ "success": true, "message": "Logged out from all devices.", "data": null, "meta": {}, "errors": null }
```

---

## POST `/api/v1/auth/change-password`

| Field | Type | Rules |
|---|---|---|
| `current_password` | string | required, must match |
| `password` | string | required, confirmed, different from current. Local: min 8 with letters and numbers. Production: min 10, mixed case, numbers, symbols, and not found in breach lists |
| `password_confirmation` | string | must equal `password` |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/auth/change-password \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"current_password":"password","password":"NewSecret456","password_confirmation":"NewSecret456"}'
```

**200 OK:** `"message": "Password changed. Other devices have been logged out."` The current token stays valid.

**422 examples**

```json
{ "errors": { "current_password": ["The password is incorrect."] } }
{ "errors": { "password": ["The password field confirmation does not match."] } }
```
