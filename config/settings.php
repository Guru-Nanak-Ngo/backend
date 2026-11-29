<?php

/*
|--------------------------------------------------------------------------
| Admin settings schema
|--------------------------------------------------------------------------
|
| Every setting an administrator can change through the API. Values are
| stored in the `settings` table; anything not stored falls back to the
| default below. Read with app(Settings::class)->get('group.key').
|
| type:      string | text | bool | int | decimal | enum | email | url
| secret:    encrypted at rest, never returned (only has_value + preview)
| readonly:  computed/managed by the system, not writable via PUT
|
| view / update: permission required to read / change the group.
*/

return [

    'hospital' => [
        'label' => 'Hospital profile',
        'view' => 'settings.view',
        'update' => 'settings.update',
        'keys' => [
            'name' => ['type' => 'string', 'default' => 'Guru Nanak Hospital', 'label' => 'Hospital name', 'max' => 150],
            'phone' => ['type' => 'string', 'default' => null, 'label' => 'Main phone number', 'max' => 30],
            'email' => ['type' => 'email', 'default' => null, 'label' => 'Main email'],
            'address' => ['type' => 'text', 'default' => null, 'label' => 'Physical address', 'max' => 500],
            'public_booking_url' => ['type' => 'url', 'default' => null, 'label' => 'Public booking page URL', 'description' => 'Link to the React booking page, included in patient messages.'],
        ],
    ],

    'appointments' => [
        'label' => 'Appointments',
        'view' => 'settings.view',
        'update' => 'settings.update',
        'keys' => [
            'public_booking_enabled' => ['type' => 'bool', 'default' => true, 'label' => 'Allow public online booking'],
            'require_approval_public' => ['type' => 'bool', 'default' => true, 'label' => 'Public bookings need staff approval'],
            'require_approval_staff' => ['type' => 'bool', 'default' => false, 'label' => 'Staff bookings need approval'],
            'require_approval_on_patient_reschedule' => ['type' => 'bool', 'default' => true, 'label' => 'Patient reschedules need re-approval'],
            'min_lead_minutes' => ['type' => 'int', 'default' => 60, 'min' => 0, 'max' => 10080, 'label' => 'Minimum notice before a slot (minutes)'],
            'max_days_ahead' => ['type' => 'int', 'default' => 30, 'min' => 1, 'max' => 365, 'label' => 'How far ahead patients can book (days)'],
            'allow_patient_cancel' => ['type' => 'bool', 'default' => true, 'label' => 'Patients may cancel'],
            'cancel_cutoff_hours' => ['type' => 'int', 'default' => 2, 'min' => 0, 'max' => 168, 'label' => 'Patients cannot cancel within (hours)'],
            'allow_patient_reschedule' => ['type' => 'bool', 'default' => true, 'label' => 'Patients may reschedule'],
            'max_reschedules' => ['type' => 'int', 'default' => 2, 'min' => 0, 'max' => 10, 'label' => 'Maximum reschedules per appointment'],
            'max_active_bookings_per_phone' => ['type' => 'int', 'default' => 3, 'min' => 1, 'max' => 20, 'label' => 'Max active public bookings per phone'],
            'default_slot_minutes' => ['type' => 'int', 'default' => 30, 'min' => 5, 'max' => 240, 'label' => 'Default slot length (minutes)'],
        ],
    ],

    'registration' => [
        'label' => 'Patient registration',
        'view' => 'settings.view',
        'update' => 'settings.update',
        'keys' => [
            'require_before_check_in' => ['type' => 'bool', 'default' => true, 'label' => 'Patients must be registered (KYC) before check-in'],
            'require_identification_for_adults' => ['type' => 'bool', 'default' => true, 'label' => 'Adults must provide an identification document'],
            'adult_age' => ['type' => 'int', 'default' => 18, 'min' => 1, 'max' => 25, 'label' => 'Age from which identification is required'],
        ],
    ],

    'triage' => [
        'label' => 'Triage & vitals',
        'view' => 'settings.view',
        'update' => 'settings.update',
        'keys' => [
            'require_before_consultation' => ['type' => 'bool', 'default' => true, 'label' => 'Doctors can only start a consultation after nurse triage'],
        ],
    ],

    'visits' => [
        'label' => 'Visits & patient tags',
        'view' => 'settings.view',
        'update' => 'settings.update',
        'keys' => [
            'auto_checkout_on_completion' => ['type' => 'bool', 'default' => false, 'label' => 'Check out outpatient visits automatically when the consultation is completed', 'description' => 'Leave off if patients usually continue to the lab or pharmacy after seeing the doctor.'],
            'stale_after_hours' => ['type' => 'int', 'default' => 12, 'min' => 1, 'max' => 168, 'label' => 'Flag outpatient visits still open after (hours)'],
        ],
    ],

    'pharmacy' => [
        'label' => 'Pharmacy',
        'view' => 'settings.view',
        'update' => 'settings.manage_payments',
        'keys' => [
            'billing_enabled' => ['type' => 'bool', 'default' => false, 'label' => 'Bill patients for drugs dispensed'],
            'payment_timing' => [
                'type' => 'enum', 'default' => 'before_dispense', 'label' => 'When patients pay for drugs',
                'options' => [
                    'before_dispense' => 'Before the drugs are handed over',
                    'at_checkout' => 'Added to the visit bill, paid before checkout',
                ],
            ],
            'block_checkout_with_balance' => ['type' => 'bool', 'default' => true, 'label' => 'Block visit checkout while the bill has a balance (when billing is on)'],
        ],
    ],

    'lab' => [
        'label' => 'Laboratory',
        'view' => 'settings.view',
        'update' => 'settings.update',
        'keys' => [
            'require_wristband_scan_for_collection' => ['type' => 'bool', 'default' => false, 'label' => 'Require scanning the patient wristband (QR/RFID) before collecting samples'],
        ],
    ],

    'ai' => [
        'label' => 'AI consultation notes',
        'view' => 'settings.update',
        'update' => 'settings.update',
        'keys' => [
            'notes_enabled' => ['type' => 'bool', 'default' => false, 'label' => 'Enable AI consultation notes (mic streaming + Claude drafts)'],
            'anthropic_api_key' => ['type' => 'string', 'default' => null, 'secret' => true, 'label' => 'Anthropic (Claude) API key', 'max' => 255],
            'claude_model' => [
                'type' => 'enum', 'default' => 'claude-opus-5-5', 'label' => 'Claude model',
                'options' => [
                    'claude-opus-5-5' => 'Claude Opus 5.5 (best quality)',
                    'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (faster, cheaper)',
                    'claude-haiku-5-5' => 'Claude Haiku 5.5 (fastest, cheapest)',
                ],
            ],
            'azure_speech_key' => ['type' => 'string', 'default' => null, 'secret' => true, 'label' => 'Azure Speech key', 'max' => 255],
            'azure_speech_region' => ['type' => 'string', 'default' => 'southafricanorth', 'label' => 'Azure Speech region', 'max' => 40],
            'default_language' => [
                'type' => 'enum', 'default' => 'en-KE', 'label' => 'Default consultation language',
                'options' => ['en-KE' => 'English (Kenya)', 'sw-KE' => 'Swahili (Kenya)'],
            ],
        ],
    ],

    'billing' => [
        'label' => 'Appointment charges',
        'view' => 'billing.view',
        'update' => 'settings.manage_payments',
        'keys' => [
            'appointment_fees_enabled' => ['type' => 'bool', 'default' => false, 'label' => 'Charge for appointments'],
            'payment_timing' => [
                'type' => 'enum', 'default' => 'at_booking', 'label' => 'When patients pay',
                'options' => [
                    'at_booking' => 'At booking (STK push immediately, slot held until paid)',
                    'on_approval' => 'When the appointment is approved',
                    'at_reception' => 'At reception on arrival',
                ],
            ],
            'payment_window_minutes' => ['type' => 'int', 'default' => 15, 'min' => 2, 'max' => 1440, 'label' => 'Time allowed to pay before an unpaid booking expires (minutes)'],
            'default_fee' => ['type' => 'decimal', 'default' => 0, 'min' => 0, 'max' => 1000000, 'label' => 'Default consultation fee'],
            'currency' => ['type' => 'enum', 'default' => 'KES', 'options' => ['KES' => 'Kenyan Shilling'], 'label' => 'Currency'],
            'allow_waivers' => ['type' => 'bool', 'default' => true, 'label' => 'Allow authorised staff to waive fees'],
        ],
    ],

    'mpesa' => [
        'label' => 'M-Pesa (Daraja) STK push',
        'view' => 'settings.manage_payments',
        'update' => 'settings.manage_payments',
        'keys' => [
            'enabled' => ['type' => 'bool', 'default' => false, 'label' => 'Enable M-Pesa STK push'],
            'environment' => ['type' => 'enum', 'default' => 'sandbox', 'options' => ['sandbox' => 'Sandbox (testing)', 'production' => 'Production (live)'], 'label' => 'Environment'],
            'consumer_key' => ['type' => 'string', 'default' => null, 'secret' => true, 'label' => 'Consumer key', 'max' => 255],
            'consumer_secret' => ['type' => 'string', 'default' => null, 'secret' => true, 'label' => 'Consumer secret', 'max' => 255],
            'passkey' => ['type' => 'string', 'default' => null, 'secret' => true, 'label' => 'Lipa na M-Pesa passkey', 'max' => 255],
            'shortcode' => ['type' => 'string', 'default' => null, 'label' => 'Business shortcode (paybill / store number)', 'max' => 20],
            'transaction_type' => [
                'type' => 'enum', 'default' => 'CustomerPayBillOnline', 'label' => 'Transaction type',
                'options' => ['CustomerPayBillOnline' => 'Paybill', 'CustomerBuyGoodsOnline' => 'Buy goods (till)'],
            ],
            'party_b' => ['type' => 'string', 'default' => null, 'label' => 'Till number (buy goods only; defaults to shortcode)', 'max' => 20],
            'account_reference_prefix' => ['type' => 'string', 'default' => 'GNH', 'label' => 'Account reference prefix', 'max' => 6],
            'callback_token' => ['type' => 'string', 'default' => null, 'secret' => true, 'readonly' => true, 'label' => 'Callback token'],
        ],
    ],

];
