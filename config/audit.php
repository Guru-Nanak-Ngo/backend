<?php

return [

    /*
    | Attributes never written to old_values/new_values. When one of them
    | changes the log stores "[redacted]" so the change itself is still visible.
    | Models may add their own via a `$auditRedact` property.
    */
    'redact' => [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ],

    /*
    | Attributes ignored entirely (noise).
    */
    'ignore' => [
        'created_at',
        'updated_at',
    ],

    /*
    | Retention in days for `php artisan audit:prune`. Null disables pruning:
    | medical audit trails are usually kept for years, so set this deliberately.
    */
    'retention_days' => env('AUDIT_RETENTION_DAYS'),

];
