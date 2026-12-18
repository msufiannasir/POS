<?php

/*
|--------------------------------------------------------------------------
| Subscription plans (Basic / Max / Pro)
|--------------------------------------------------------------------------
| Single source of truth for the Create-Site wizard and plan enforcement.
|
| Each plan maps to:
|   - name, tagline, price      : shown on the wizard plan cards
|   - backup_mode               : stored on companies.backup_mode
|   - daily_local_backup        : desktop runs an automatic DAILY backup on the shop's own PC
|   - cloud_backup              : backups are also copied to the cloud / OneDrive
|   - cloud_retention_days      : how long cloud backups are kept before older ones are purged
|                                 (7 = one week, 30 = one month; null = no cloud backups)
|   - features                  : the feature keys (config/features.php) this plan UNLOCKS.
|                                 On create, every catalog feature NOT in this list is written
|                                 as a DISABLED company_features row (scope=superadmin) — the
|                                 exact mechanism Feature Control uses. So a plan == a feature preset.
|   - included / excluded       : human-readable bullets for the wizard card (display only).
|
| Backup policy (per the shop owner's spec):
|   - Basic : manual local backup only (no automatic backups, no Drive).
|   - Max   : manual local backup + automatic daily backups to Drive, kept 7 days.
|   - Pro   : manual local backup + automatic daily backups to Drive, kept 30 days,
|            plus manual backup to Drive.
|
| 'trial_days', 'support_whatsapp' and 'warn_days' are platform-wide knobs.
*/

return [

    // How many days a trial lasts when the "Trial period" box is ticked in the wizard.
    'trial_days' => 14,

    // WhatsApp number the navbar "Renew" button opens (international format, no +, e.g. 923001234567).
    // Leave blank to show a plain "contact support to renew" message instead of opening WhatsApp.
    'support_whatsapp' => '',

    // Within how many days of expiry the navbar countdown bar appears ("last month" = 30).
    'warn_days' => 30,

    'plans' => [

        'basic' => [
            'name'                => 'Basic',
            'tagline'             => 'Offline desktop POS, core features, manual local backups.',
            'price'               => 'Free',       // display label on the wizard card
            'price_monthly'       => 0,            // numeric PKR/month — drives MRR/ARR (super-admin dashboards)
            'currency'            => 'PKR',
            'seat_limit'          => 1,            // max users / license keys ("Licenses X/Y")
            'storage_gb'          => 5,            // default storage quota (GB); per-shop override on companies
            'backup_mode'         => 'local_manual',
            'daily_local_backup'  => false,
            'cloud_backup'        => false,
            'cloud_retention_days'=> null,
            'features'    => [
                'products', 'sales', 'pos', 'purchases', 'quotations',
                'sale_return', 'purchase_return', 'exchange', 'adjustments', 'transfers',
                'accounting', 'people', 'reports', 'settings',
                'credit_sale', 'credit_delete', 'wholesale',
                'daily_alerts', 'cash_register', 'shop_audit',
                'projects', 'tasks', 'hrm',
            ],
            'included' => [
                'Full offline POS (desktop .exe)',
                'All core POS features',
                'Version update on request',
                'Manual local backup',
            ],
            'excluded' => [
                'Automatic daily backups to Drive',
                'Manual backup to Drive',
                'Mobile selling',
                'AI features',
            ],
        ],

        'max' => [
            'name'                => 'Max',
            'tagline'             => 'Mobile selling, product photos, automatic daily backups to Drive kept 7 days.',
            'price'               => 'Popular',    // display label on the wizard card
            'price_monthly'       => 3000,         // numeric PKR/month (placeholder — adjust to real pricing)
            'currency'            => 'PKR',
            'seat_limit'          => 3,
            'storage_gb'          => 20,
            'backup_mode'         => 'local_auto_cloud',
            'daily_local_backup'  => true,
            'cloud_backup'        => true,
            'cloud_retention_days'=> 7,    // Max: keep Drive backups 7 days
            'features'    => [
                // everything in Basic …
                'products', 'sales', 'pos', 'purchases', 'quotations',
                'sale_return', 'purchase_return', 'exchange', 'adjustments', 'transfers',
                'accounting', 'people', 'reports', 'settings',
                'credit_sale', 'credit_delete', 'wholesale',
                'daily_alerts', 'cash_register', 'shop_audit',
                'projects', 'tasks', 'hrm',
                // … plus mobile + sharing + QR
                'phone_scanner', 'mobile_send_to_bill', 'mobile_sell_here', 'mobile_add_product',
                'mobile_sale_approval', 'mobile_monitor',
                'payqr', 'payment_proof', 'whatsapp_invoice', 'customer_pricecheck',
            ],
            'included' => [
                'Always on the latest version',
                'Mobile selling — 1 salesperson',
                'Mobile product create / update + photo uploads',
                'Mobile invoice sharing (text)',
                'Manual local backup',
                'Automatic daily backups to Drive',
                'Backups kept 7 days',
            ],
            'excluded' => [
                'Manual backup to Drive',
                'AI features',
            ],
        ],

        'pro' => [
            'name'                => 'Pro',
            'tagline'             => 'Everything, plus AI bill reading, two-way sync, automatic daily backups to Drive kept 30 days.',
            'price'               => 'All features',  // display label on the wizard card
            'price_monthly'       => 6000,            // numeric PKR/month (placeholder — adjust to real pricing)
            'currency'            => 'PKR',
            'seat_limit'          => 10,
            'storage_gb'          => 100,
            'backup_mode'         => 'local_auto_cloud',
            'daily_local_backup'  => true,
            'cloud_backup'        => true,
            'cloud_retention_days'=> 30,   // Pro: keep Drive backups 30 days
            // Pro unlocks the entire catalogue — resolved at runtime so new features are
            // automatically part of Pro without editing this list.
            'features'    => '*',
            'included' => [
                'Desktop app + cloud, both active',
                'Two-way sync (offline + cloud)',
                'Multi-device mobile selling',
                'Mobile PDF invoice sharing',
                'Upload old bill pictures (AI reads them)',
                'Payment-proof attachments',
                'Manual local backup',
                'Automatic daily backups to Drive',
                'Backups kept 30 days',
                'Manual backup to Drive',
            ],
            'excluded' => [],
        ],

    ],
];
