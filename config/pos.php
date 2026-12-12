<?php

/*
| POS settings shared by the API. Permission ids must match the Permission type
| in the frontend (src/types/backoffice.ts).
*/

return [

    'permissions' => [
        'pos.billing' => 'Take orders and payments',
        'pos.discount' => 'Give discounts',
        'pos.cancel' => 'Cancel orders and void items',
        'pos.refund' => 'Issue refunds',
        'kitchen.view' => 'Use kitchen display',
        'menu.edit' => 'Edit menu and prices',
        'inventory.edit' => 'Adjust stock and purchases',
        'reports.view' => 'View sales reports',
        'staff.manage' => 'Manage staff and roles',
        'settings.edit' => 'Change settings',
    ],

    // Starting permissions per role. The owner always has every permission, whatever the table says.
    'default_role_permissions' => [
        'manager' => ['pos.billing', 'pos.discount', 'pos.cancel', 'pos.refund', 'kitchen.view', 'menu.edit', 'inventory.edit', 'reports.view', 'staff.manage'],
        'cashier' => ['pos.billing', 'pos.discount', 'kitchen.view'],
        'waiter' => ['pos.billing', 'kitchen.view'],
        'chef' => ['kitchen.view', 'inventory.edit'],
    ],

    // Lets the owner put the sample data back from Settings (POST /api/sample-data/reset).
    // On by default only in local, so real restaurant data on a server is never wiped.
    'allow_sample_reset' => (bool) env('POS_ALLOW_SAMPLE_RESET', env('APP_ENV') === 'local'),

    // Local time zone of the restaurant. The database stores UTC.
    'timezone' => env('POS_TIMEZONE', 'Asia/Kolkata'),

    // Used when a settings group has not been saved yet. Same values as the frontend defaults.
    'settings_defaults' => json_decode(
        (string) @file_get_contents(database_path('seeders/data/catalog.json')),
        true,
    )['settings'] ?? [],

    'pin' => [
        // Failed PINs in a row before the account is locked, and for how long.
        'max_attempts' => (int) env('POS_PIN_MAX_ATTEMPTS', 5),
        'lock_minutes' => (int) env('POS_PIN_LOCK_MINUTES', 5),
    ],

];
