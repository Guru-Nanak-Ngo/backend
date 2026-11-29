# Roles & Permissions (Role Matrix)

Access control uses [spatie/laravel-permission](https://spatie.be/docs/laravel-permission). **`config/rbac.php` is the single source of truth.**

- Permissions are named `<module>.<action>`, for example `patients.view` or `prescriptions.dispense`.
- Actions ending in `_own` (`appointments.view_own`) mean the user may only act on records that belong to them. Each module's policy enforces that scope.
- `super_admin` passes every check (`Gate::before`).
- Nobody except a super admin can edit a super admin's account, give out the `super_admin` role, or edit the `super_admin` role.
- A non-super admin can't grant a permission they don't hold themselves, which prevents privilege escalation.
- Users can't change their own roles or status, and can't delete their own account.

## Roles

| Key | Abbr. | Label | Purpose |
|---|---|---|---|
| `super_admin` | SA | Super Administrator | Full system access, including other administrators |
| `hospital_admin` | HA | Hospital Administrator | Staff accounts, roles, settings, reports, oversight (read-only on clinical data) |
| `doctor` | DR | Doctor | Consultations, medical records, prescriptions, lab orders |
| `nurse` | NU | Nurse | Vitals and notes, assisting doctors |
| `receptionist` | RE | Receptionist | Patient registration, appointments, invoices |
| `pharmacist` | PH | Pharmacist | Pharmacy stock, dispensing |
| `lab_technician` | LT | Lab Technician | Lab orders and results |
| `accountant` | AC | Accountant | Billing, refunds, financial reports |
| `ai_agent` | AI | AI Booking Agent | Service account for the AI phone agent: book, reschedule, cancel (token from settings, see [ai-agent.md](ai-agent.md)) |
| `patient` | PT | Patient | Self-service (mobile/web): own data only |

## Full matrix

This table is generated from `config/rbac.php`. Regenerate it whenever that file changes.

| Permission | SA | HA | DR | NU | RE | PH | LT | AC | AI | PT |
|---|---|---|---|---|---|---|---|---|---|---|
| `users.view` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `users.create` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `users.update` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `users.delete` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `users.suspend` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `users.assign_roles` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `roles.view` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `roles.update` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `patients.view` | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | · |
| `patients.create` | ✅ | ✅ | ✅ | ✅ | ✅ | · | · | · | ✅ | · |
| `patients.update` | ✅ | ✅ | ✅ | ✅ | ✅ | · | · | · | · | · |
| `patients.delete` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `patients.register` | ✅ | ✅ | · | ✅ | ✅ | · | · | · | · | · |
| `patients.merge` | ✅ | ✅ | · | · | ✅ | · | · | · | · | · |
| `patients.view_own` | ✅ | · | · | · | · | · | · | · | · | ✅ |
| `patients.update_own` | ✅ | · | · | · | · | · | · | · | · | ✅ |
| `departments.view` | ✅ | ✅ | ✅ | ✅ | ✅ | · | · | · | ✅ | · |
| `departments.manage` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `schedules.view` | ✅ | ✅ | ✅ | ✅ | ✅ | · | · | · | ✅ | · |
| `schedules.manage` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `schedules.manage_own` | ✅ | · | ✅ | · | · | · | · | · | · | · |
| `visits.view` | ✅ | ✅ | ✅ | ✅ | ✅ | · | · | · | · | · |
| `visits.open` | ✅ | ✅ | · | ✅ | ✅ | · | · | · | · | · |
| `visits.update` | ✅ | ✅ | ✅ | ✅ | · | · | · | · | · | · |
| `visits.checkout` | ✅ | ✅ | · | ✅ | ✅ | · | · | · | · | · |
| `tags.view` | ✅ | ✅ | · | ✅ | ✅ | · | · | · | · | · |
| `tags.manage` | ✅ | ✅ | · | · | ✅ | · | · | · | · | · |
| `tags.assign` | ✅ | ✅ | · | ✅ | ✅ | · | · | · | · | · |
| `tags.scan` | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | · | · | · |
| `vitals.view` | ✅ | ✅ | ✅ | ✅ | · | · | · | · | · | · |
| `vitals.record` | ✅ | · | ✅ | ✅ | · | · | · | · | · | · |
| `triage.view` | ✅ | ✅ | ✅ | ✅ | ✅ | · | · | · | · | · |
| `triage.perform` | ✅ | · | · | ✅ | · | · | · | · | · | · |
| `consultations.view` | ✅ | ✅ | ✅ | ✅ | · | · | · | · | · | · |
| `consultations.conduct` | ✅ | · | ✅ | · | · | · | · | · | · | · |
| `consultations.sign` | ✅ | · | ✅ | · | · | · | · | · | · | · |
| `appointments.view` | ✅ | ✅ | ✅ | ✅ | ✅ | · | · | ✅ | ✅ | · |
| `appointments.create` | ✅ | ✅ | ✅ | · | ✅ | · | · | · | ✅ | · |
| `appointments.update` | ✅ | ✅ | ✅ | · | ✅ | · | · | · | · | · |
| `appointments.cancel` | ✅ | ✅ | · | · | ✅ | · | · | · | ✅ | · |
| `appointments.approve` | ✅ | ✅ | · | · | ✅ | · | · | · | · | · |
| `appointments.check_in` | ✅ | ✅ | · | ✅ | ✅ | · | · | · | · | · |
| `appointments.start` | ✅ | ✅ | ✅ | · | · | · | · | · | · | · |
| `appointments.complete` | ✅ | ✅ | ✅ | · | · | · | · | · | · | · |
| `appointments.mark_no_show` | ✅ | ✅ | ✅ | · | ✅ | · | · | · | · | · |
| `appointments.reschedule` | ✅ | ✅ | ✅ | · | ✅ | · | · | · | ✅ | · |
| `appointments.view_own` | ✅ | · | · | · | · | · | · | · | · | ✅ |
| `appointments.create_own` | ✅ | · | · | · | · | · | · | · | · | ✅ |
| `appointments.cancel_own` | ✅ | · | · | · | · | · | · | · | · | ✅ |
| `appointments.reschedule_own` | ✅ | · | · | · | · | · | · | · | · | ✅ |
| `medical_records.view` | ✅ | ✅ | ✅ | ✅ | · | · | · | · | · | · |
| `medical_records.create` | ✅ | · | ✅ | ✅ | · | · | · | · | · | · |
| `medical_records.update` | ✅ | · | ✅ | ✅ | · | · | · | · | · | · |
| `medical_records.delete` | ✅ | · | ✅ | · | · | · | · | · | · | · |
| `medical_records.view_own` | ✅ | · | · | · | · | · | · | · | · | ✅ |
| `prescriptions.view` | ✅ | ✅ | ✅ | ✅ | · | ✅ | · | · | · | · |
| `prescriptions.create` | ✅ | · | ✅ | · | · | · | · | · | · | · |
| `prescriptions.update` | ✅ | · | ✅ | · | · | · | · | · | · | · |
| `prescriptions.delete` | ✅ | · | ✅ | · | · | · | · | · | · | · |
| `prescriptions.dispense` | ✅ | · | · | · | · | ✅ | · | · | · | · |
| `prescriptions.view_own` | ✅ | · | · | · | · | · | · | · | · | ✅ |
| `lab_orders.view` | ✅ | ✅ | ✅ | ✅ | · | · | ✅ | · | · | · |
| `lab_orders.create` | ✅ | · | ✅ | · | · | · | · | · | · | · |
| `lab_orders.update` | ✅ | · | ✅ | · | · | · | ✅ | · | · | · |
| `lab_orders.delete` | ✅ | · | · | · | · | · | · | · | · | · |
| `lab_orders.collect` | ✅ | · | · | ✅ | · | · | ✅ | · | · | · |
| `lab_orders.record_results` | ✅ | · | · | · | · | · | ✅ | · | · | · |
| `lab_orders.view_own` | ✅ | · | · | · | · | · | · | · | · | ✅ |
| `pharmacy.view` | ✅ | ✅ | · | · | · | ✅ | · | ✅ | · | · |
| `pharmacy.create` | ✅ | · | · | · | · | ✅ | · | · | · | · |
| `pharmacy.update` | ✅ | · | · | · | · | ✅ | · | · | · | · |
| `pharmacy.delete` | ✅ | · | · | · | · | ✅ | · | · | · | · |
| `payments.view` | ✅ | ✅ | · | · | ✅ | ✅ | · | ✅ | · | · |
| `payments.collect` | ✅ | ✅ | · | · | ✅ | ✅ | · | ✅ | · | · |
| `payments.waive` | ✅ | ✅ | · | · | · | · | · | ✅ | · | · |
| `billing.view` | ✅ | ✅ | · | · | ✅ | ✅ | · | ✅ | · | · |
| `billing.create` | ✅ | · | · | · | ✅ | · | · | ✅ | · | · |
| `billing.update` | ✅ | · | · | · | ✅ | · | · | ✅ | · | · |
| `billing.delete` | ✅ | · | · | · | · | · | · | ✅ | · | · |
| `billing.refund` | ✅ | · | · | · | · | · | · | ✅ | · | · |
| `billing.view_own` | ✅ | · | · | · | · | · | · | · | · | ✅ |
| `reports.view` | ✅ | ✅ | ✅ | · | · | · | · | ✅ | · | · |
| `reports.export` | ✅ | ✅ | · | · | · | · | · | ✅ | · | · |
| `audit_logs.view` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `settings.view` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `settings.update` | ✅ | ✅ | · | · | · | · | · | · | · | · |
| `settings.manage_payments` | ✅ | ✅ | · | · | · | · | · | · | · | · |

## Changing the matrix

1. Edit `config/rbac.php`. You can add a module or action under `modules`, and give it to roles under `roles.<role>.permissions`. Wildcards: `*` (everything), `billing.*` (every billing action), `*.view` (the `view` action of every module).
2. Run `php artisan rbac:sync`, which also runs during seeding and in the release script. It is idempotent: it creates new permissions, deletes ones that were removed, and resets the **system roles** to match the file. Custom roles created in the database are left alone.
3. Update `tests/Feature/Policies/RoleMatrixTest.php` if a business rule changed, and update the table above.

> A typo in a pattern (`patient.view`) makes `rbac:sync` fail loudly, so nobody silently loses access.

## Using permissions in clients

`POST /auth/login` and `GET /auth/me` return `permissions: string[]`. Use them to show or hide UI:

```ts
const can = (p: string) => me.permissions.includes(p);
if (can('prescriptions.create')) showPrescribeButton();
```

The server still enforces every permission. A forbidden call returns **403** `"You do not have permission to perform this action."`

---

## Endpoints

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/roles` | `roles.view` |
| GET | `/api/v1/roles/{name}` | `roles.view` |
| GET | `/api/v1/roles/matrix` | `roles.view` |
| GET | `/api/v1/permissions` | `roles.view` |
| PUT | `/api/v1/roles/{name}/permissions` | `roles.update` |
| PUT | `/api/v1/users/{id}/roles` | `users.assign_roles` (see [users.md](users.md)) |

### GET `/api/v1/roles`

```bash
curl https://nanak-api.techlup.co.ke/api/v1/roles -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
```

```json
{
  "success": true,
  "message": "OK",
  "data": [
    {
      "name": "doctor",
      "label": "Doctor",
      "description": "Consults patients, writes records, prescriptions and lab orders.",
      "is_system": true,
      "users_count": 12,
      "permissions": ["appointments.create", "appointments.update", "appointments.view", "..."]
    }
  ],
  "meta": {},
  "errors": null
}
```

`is_system` is `true` for roles defined in `config/rbac.php`.

### GET `/api/v1/roles/{name}`

Returns a single role in the same shape. Unknown name → `404`.

### GET `/api/v1/roles/matrix`

Returns everything an admin "permission grid" screen needs in one call. Each `modules` entry is a row group, and each `roles` entry is a column.

```json
{
  "data": {
    "modules": {
      "users": ["view", "create", "update", "delete", "suspend", "assign_roles"],
      "prescriptions": ["view", "create", "update", "delete", "dispense", "view_own"]
    },
    "roles": [
      { "name": "pharmacist", "label": "Pharmacist", "permissions": ["pharmacy.create", "prescriptions.dispense", "..."] }
    ]
  }
}
```

### GET `/api/v1/permissions`

```json
{
  "data": [
    { "module": "users", "permissions": ["users.view", "users.create", "users.update", "users.delete", "users.suspend", "users.assign_roles"] },
    { "module": "audit_logs", "permissions": ["audit_logs.view"] }
  ]
}
```

### PUT `/api/v1/roles/{name}/permissions`

Replaces **all** permissions of the role.

| Field | Type | Rules |
|---|---|---|
| `permissions` | string[] | present (may be `[]`), each must be an existing permission name |

```bash
curl -X PUT https://nanak-api.techlup.co.ke/api/v1/roles/nurse/permissions \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"permissions":["patients.view","appointments.view","medical_records.view"]}'
```

**200:** the updated role, with `message: "Role permissions updated."`

| Status | Cause |
|---|---|
| 403 | Missing `roles.update`, target is `super_admin`, or granting a permission the caller doesn't hold |
| 404 | Unknown role |
| 422 | Unknown permission name (`errors["permissions.0"]`) |

> ⚠️ `php artisan rbac:sync` (which runs on every release) resets system roles to `config/rbac.php`. Use this endpoint for urgent changes, and make permanent changes in the config file.
