<?php

/*
|--------------------------------------------------------------------------
| Role & permission matrix (single source of truth)
|--------------------------------------------------------------------------
|
| Permissions are named "<module>.<action>". Roles list their permissions
| using exact names or wildcards:
|   "patients.*"   every action of the patients module
|   "*.view"       the "view" action of every module that has one
|   "*"            everything (super_admin only)
|
| After editing this file run:  php artisan rbac:sync
| (also executed by the RolePermissionSeeder). Permissions removed here are
| deleted from the database; roles not listed here (custom roles) are kept.
|
| "*_own" actions mean "only records that belong to me" and are enforced by
| each module's policy.
*/

return [

    'guard' => 'web',

    /*
    | The role that bypasses every check and can only be managed by itself.
    */
    'super_admin_role' => 'super_admin',

    'modules' => [
        'users' => ['view', 'create', 'update', 'delete', 'suspend', 'assign_roles'],
        'roles' => ['view', 'update'],
        'patients' => ['view', 'create', 'update', 'delete', 'register', 'merge', 'view_own', 'update_own'],
        'departments' => ['view', 'manage'],
        'schedules' => ['view', 'manage', 'manage_own'],
        'visits' => ['view', 'open', 'update', 'checkout'],
        'tags' => ['view', 'manage', 'assign', 'scan'],
        'vitals' => ['view', 'record'],
        'triage' => ['view', 'perform'],
        'consultations' => ['view', 'conduct', 'sign'],
        'appointments' => [
            'view', 'create', 'update', 'cancel', 'approve', 'check_in', 'start', 'complete', 'mark_no_show', 'reschedule',
            'view_own', 'create_own', 'cancel_own', 'reschedule_own',
        ],
        'medical_records' => ['view', 'create', 'update', 'delete', 'view_own'],
        'prescriptions' => ['view', 'create', 'update', 'delete', 'dispense', 'view_own'],
        'lab_orders' => ['view', 'create', 'update', 'delete', 'collect', 'record_results', 'view_own'],
        'pharmacy' => ['view', 'create', 'update', 'delete'],
        'payments' => ['view', 'collect', 'waive'],
        'billing' => ['view', 'create', 'update', 'delete', 'refund', 'view_own'],
        'reports' => ['view', 'export'],
        'audit_logs' => ['view'],
        'settings' => ['view', 'update', 'manage_payments'],
    ],

    'roles' => [
        'super_admin' => [
            'label' => 'Super Administrator',
            'description' => 'Full system access, including other administrators.',
            'permissions' => ['*'],
        ],

        'hospital_admin' => [
            'label' => 'Hospital Administrator',
            'description' => 'Runs the hospital: staff accounts, roles, settings, reports and oversight.',
            'permissions' => [
                'users.*', 'roles.*', 'settings.*', 'reports.*', 'departments.*', 'schedules.view', 'schedules.manage',
                'patients.view', 'patients.create', 'patients.update', 'patients.delete', 'patients.register', 'patients.merge',
                'appointments.view', 'appointments.create', 'appointments.update', 'appointments.cancel',
                'appointments.approve', 'appointments.check_in', 'appointments.start', 'appointments.complete',
                'appointments.mark_no_show', 'appointments.reschedule',
                'payments.*', 'visits.*', 'tags.*',
                '*.view', 'audit_logs.view',
            ],
        ],

        'doctor' => [
            'label' => 'Doctor',
            'description' => 'Consults patients, writes records, prescriptions and lab orders.',
            'permissions' => [
                'patients.view', 'patients.create', 'patients.update',
                'departments.view', 'schedules.view', 'schedules.manage_own',
                'appointments.view', 'appointments.create', 'appointments.update',
                'appointments.start', 'appointments.complete', 'appointments.mark_no_show', 'appointments.reschedule',
                'visits.view', 'visits.update', 'tags.scan', 'vitals.view', 'vitals.record', 'triage.view',
                'consultations.view', 'consultations.conduct', 'consultations.sign',
                'medical_records.view', 'medical_records.create', 'medical_records.update', 'medical_records.delete',
                'prescriptions.view', 'prescriptions.create', 'prescriptions.update', 'prescriptions.delete',
                'lab_orders.view', 'lab_orders.create', 'lab_orders.update',
                'reports.view',
            ],
        ],

        'nurse' => [
            'label' => 'Nurse',
            'description' => 'Records vitals and notes, assists doctors.',
            'permissions' => [
                'patients.view', 'patients.create', 'patients.update', 'patients.register',
                'departments.view', 'schedules.view',
                'appointments.view', 'appointments.check_in',
                'visits.view', 'visits.open', 'visits.update', 'visits.checkout',
                'tags.view', 'tags.assign', 'tags.scan', 'vitals.view', 'vitals.record', 'triage.view', 'triage.perform',
                'consultations.view',
                'medical_records.view', 'medical_records.create', 'medical_records.update',
                'prescriptions.view', 'lab_orders.view', 'lab_orders.collect',
            ],
        ],

        'receptionist' => [
            'label' => 'Receptionist',
            'description' => 'Registers patients, books appointments, raises invoices.',
            'permissions' => [
                'patients.view', 'patients.create', 'patients.update', 'patients.register', 'patients.merge',
                'departments.view', 'schedules.view',
                'appointments.view', 'appointments.create', 'appointments.update', 'appointments.cancel',
                'appointments.approve', 'appointments.check_in', 'appointments.reschedule', 'appointments.mark_no_show',
                'payments.view', 'payments.collect',
                'visits.view', 'visits.open', 'visits.checkout',
                'tags.view', 'tags.manage', 'tags.assign', 'tags.scan', 'triage.view',
                'billing.view', 'billing.create', 'billing.update',
            ],
        ],

        'pharmacist' => [
            'label' => 'Pharmacist',
            'description' => 'Manages pharmacy stock and dispenses prescriptions.',
            'permissions' => [
                'patients.view',
                'prescriptions.view', 'prescriptions.dispense',
                'pharmacy.*', 'tags.scan',
                'billing.view', 'payments.view', 'payments.collect',
            ],
        ],

        'lab_technician' => [
            'label' => 'Lab Technician',
            'description' => 'Processes lab orders and records results.',
            'permissions' => [
                'patients.view',
                'lab_orders.view', 'lab_orders.update', 'lab_orders.collect', 'lab_orders.record_results', 'tags.scan',
            ],
        ],

        'accountant' => [
            'label' => 'Accountant',
            'description' => 'Owns billing, refunds and financial reports.',
            'permissions' => [
                'patients.view', 'appointments.view', 'pharmacy.view',
                'billing.view', 'billing.create', 'billing.update', 'billing.delete', 'billing.refund',
                'payments.*',
                'reports.view', 'reports.export',
            ],
        ],

        'ai_agent' => [
            'label' => 'AI Booking Agent',
            'description' => 'Service account for the AI phone agent: finds patients and books, reschedules or cancels appointments. Token managed in settings.',
            'permissions' => [
                'departments.view', 'schedules.view', 'patients.view', 'patients.create',
                'appointments.view', 'appointments.create', 'appointments.cancel', 'appointments.reschedule',
            ],
        ],

        'patient' => [
            'label' => 'Patient',
            'description' => 'Mobile/web self-service: own profile, appointments, records and bills.',
            'permissions' => [
                'patients.view_own', 'patients.update_own',
                'appointments.view_own', 'appointments.create_own', 'appointments.cancel_own', 'appointments.reschedule_own',
                'medical_records.view_own', 'prescriptions.view_own', 'lab_orders.view_own', 'billing.view_own',
            ],
        ],
    ],
];
