# Audit Logs

An **append-only** trail of who did what, when, and from where. It covers security events and changes to records. It is built for clinical accountability, e.g. "who changed this patient's record?" or "who logged in from this IP?".

## What gets recorded

| Event | Recorded when | `old_values` / `new_values` |
|---|---|---|
| `created` | An auditable model is created | new attributes |
| `updated` | An auditable model changes | **only the changed fields**, before and after |
| `deleted` | Soft delete | — |
| `restored` | Restore from soft delete | — |
| `force_deleted` | Permanent delete | — |
| `login` | Successful login | — |
| `login_failed` | Wrong password or unknown email | `new_values.email` (the attempted email; **never the password**) |
| `logout` | `/auth/logout` or `/auth/logout-all` | — |
| `password_changed` | `/auth/change-password` | — |
| `status_changed` | `PATCH /users/{id}/status` | `status` before/after, plus `reason` |
| `roles_changed` | User created, or `PUT /users/{id}/roles` | `roles` before/after |
| `permissions_changed` | `PUT /roles/{name}/permissions` | `permissions` before/after (subject = the role) |
| `viewed` | Reserved for read-auditing sensitive records (medical records, coming with that module) | — |

Every entry also stores:
- **Actor:** user, plus a snapshot of their name and roles at that moment, so it stays accurate if the user is renamed or deleted
- **Request details:** IP, user agent, HTTP method, URL and `request_id` (the same value as the `X-Request-Id` response header)
- **`tags`:** `auth`, `security`, `rbac`, or `console` for changes made from artisan/seeders/queues

### Privacy & noise rules

- Sensitive attributes (`password`, `remember_token`, 2FA secrets) are stored as `"[redacted]"`. You can see that the password changed, but never the hash.
- `created_at`, `updated_at`, `deleted_at`, `last_login_at` and `last_login_ip` are not logged.
- A save that changes nothing meaningful writes no entry.
- A refused request (401/403/422) writes no change entry.

### Immutability

- The API has **no** create, update or delete endpoints for audit logs; they return `405`.
- The `AuditLog` model throws when anything tries to update or delete it.
- The only way to remove entries is `audit:prune`, described below.

---

## Endpoints

Both endpoints require the `audit_logs.view` permission. By default only `super_admin` and `hospital_admin` have it.

### GET `/api/v1/audit-logs`

Newest first, paginated (default 25 per page, max 100).

| Query | Example | Description |
|---|---|---|
| `user_id` | `01jdq5w8m3...` | Actor's user ULID |
| `event` | `login,login_failed` or `event[]=login` | One or more events from the table above |
| `subject_type` | `user`, `role` | Must be sent together with `subject_id` |
| `subject_id` | user ULID / role name | Full history of one record |
| `tag` | `security` | |
| `request_id` | `manual-check-0001` | Everything one request did |
| `from` / `to` | `2026-11-01` / `2026-11-30` | Inclusive dates (`to` covers the whole day) |
| `per_page`, `page` | | |

```bash
# Every security-relevant event in November
curl "https://nanak-api.techlup.co.ke/api/v1/audit-logs?tag=security&from=2026-11-01&to=2026-11-30" \
  -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"

# Full history of one user account
curl "https://nanak-api.techlup.co.ke/api/v1/audit-logs?subject_type=user&subject_id=01jdq5w8m3x1y7z2k9p4r6t0vb" \
  -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
```

**200 OK**

```json
{
  "success": true,
  "message": "OK",
  "data": [
    {
      "id": "01jdr0b7c9k2m4n6p8q0s2t4v6",
      "event": "status_changed",
      "actor": { "id": "01jdq5...", "name": "Hospital Administrator", "roles": ["hospital_admin"] },
      "subject": { "type": "user", "id": "01jdq7..." },
      "old_values": { "status": "active" },
      "new_values": { "status": "suspended", "reason": "Contract ended" },
      "tags": ["security"],
      "ip_address": "10.0.4.17",
      "user_agent": "Mozilla/5.0 ...",
      "request_id": "01JDR0B7C9...",
      "method": "PATCH",
      "url": "https://nanak-api.techlup.co.ke/api/v1/users/01jdq7.../status",
      "created_at": "2026-11-28T19:40:06+00:00"
    }
  ],
  "meta": { "pagination": { "current_page": 1, "per_page": 25, "total": 1, "last_page": 1 } },
  "errors": null
}
```

`actor` is `null` for system or console actions, and for failed logins with an unknown email.

| Status | Cause |
|---|---|
| 401 | No or invalid token |
| 403 | Missing `audit_logs.view` |
| 422 | Unknown `event` (`errors["event.0"]`), `subject_type` outside the allowed list, `to` before `from`, `per_page` > 100 |

### GET `/api/v1/audit-logs/{id}`

A single entry, by ULID. Unknown id → `404`.

---

## For backend developers

**Audit a new model.** Add the trait, plus optional redaction:

```php
use App\Concerns\Auditable;

class MedicalRecord extends Model
{
    use Auditable;

    protected array $auditRedact = ['hiv_status'];   // stored as "[redacted]"
    protected array $auditExclude = ['view_count'];  // never logged
}
```

Also register a short alias in `Relation::enforceMorphMap()` in `AppServiceProvider` (for example `'medical_record' => MedicalRecord::class`). That alias becomes the `subject.type` value.

**Log a custom event** (e.g. read access to sensitive data):

```php
app(AuditLogger::class)->log(AuditEvent::Viewed, $medicalRecord, tags: ['phi']);
```

**Bulk or system work without noise:**

```php
User::withoutAuditing(fn () => User::factory()->count(500)->create());
```

## Retention: `php artisan audit:prune`

Pruning is **off by default**, because medical audit trails are usually kept for years. To enable it:

```bash
AUDIT_RETENTION_DAYS=2555 php artisan audit:prune         # asks for confirmation
php artisan audit:prune --days=2555 --force               # non-interactive
```

Retention below 365 days is rejected. The command is not scheduled, so you have to run or schedule it deliberately.
