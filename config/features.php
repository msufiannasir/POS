<?php

/*
|--------------------------------------------------------------------------
| Per-company toggleable features (= sidebar sections)
|--------------------------------------------------------------------------
| Each feature maps to:
|   - label : shown in the super-admin "Features" toggles
|   - nav   : the sidebar data-item(s) hidden when disabled (frontend UX)
|   - paths : /api path prefixes gated by the EnsureFeatureEnabled middleware
|             (backend enforcement — the real security boundary)
|
| 'dashboard' and the super-admin panel are always available and NOT listed here.
*/

return [

    'products' => [
        'label' => 'Products',
        'nav'   => ['products'],
        'paths' => ['products', 'brands', 'categories', 'sub_categories', 'units', 'count_stock', 'barcode', 'get_products', 'show_product'],
    ],
    'sales' => [
        'label' => 'Sales',
        'nav'   => ['sales'],
        'paths' => ['sales', 'payment_sale', 'get_today_sales', 'convert_to_sale', 'sale_pdf', 'sales_print_invoice', 'payment_sale_pdf'],
    ],
    // UI-only toggle (no nav/paths) — controls whether a Delete button shows on the Credit
    // History pages. Delete itself still needs the Sales/Purchases delete permission and sends
    // the transaction to the recycle bin. The owner can turn this off in Feature Access.
    'credit_delete' => [
        'label' => 'Delete in Credit History',
        'nav'   => [],
        'paths' => [],
    ],
    'pos' => [
        'label' => 'POS',
        'nav'   => ['pos'],
        'paths' => ['pos', 'pos_settings'],
    ],
    // Phone "Sell here" sales require cashier approval instead of completing directly. Seeded OFF
    // for existing shops (opt-in): when OFF, phone sales complete as before and the Mobile Sale tab
    // is hidden; when ON, phone checkouts become pending requests the cashier approves.
    'mobile_sale_approval' => [
        'label' => 'Mobile Sale approval',
        'group' => 'mobile',
        'nav'   => ['mobile_sales'],
        'paths' => ['mobile-sales'],
    ],
    // Which MODES show on the paired phone's scanner (/m). UI-only toggles (the mobile endpoints
    // stay gated by phone_scanner). Default ON (opt-out) — super-admin hides a mode per shop in
    // Feature Control.
    'mobile_send_to_bill' => [
        'label' => 'Mobile: Send to bill',
        'group' => 'mobile',
        'nav'   => [],
        'paths' => [],
    ],
    'mobile_sell_here' => [
        'label' => 'Mobile: Sell here',
        'group' => 'mobile',
        'nav'   => [],
        'paths' => [],
    ],
    'mobile_add_product' => [
        'label' => 'Mobile: Add product',
        'group' => 'mobile',
        'nav'   => [],
        'paths' => [],
    ],
    'mobile_scan_bill' => [
        'label' => 'Mobile: Scan bill',
        'group' => 'mobile',
        'nav'   => [],
        'paths' => [],
    ],
    // UI-only: show/hide the AI Voice Assistant mic on the phone companion. The backend endpoint
    // + desktop mic stay gated by 'voice_assistant' (the master toggle).
    'mobile_voice_assistant' => [
        'label' => 'Mobile: AI Voice Assistant',
        'group' => 'mobile',
        'nav'   => [],
        'paths' => [],
    ],
    'purchases' => [
        'label' => 'Purchases',
        'nav'   => ['purchases'],
        'paths' => ['purchases', 'payment_purchase', 'purchase_pdf', 'payment_purchase_pdf'],
    ],
    'quotations' => [
        'label' => 'Quotations (Estimates)',
        'nav'   => ['quotations'],
        'paths' => ['quotations', 'quote_pdf'],
    ],
    'sale_return' => [
        'label' => 'Sales Return',
        'nav'   => ['sale_return'],
        'paths' => ['returns/sale', 'return_sale_pdf', 'payment/returns_sale'],
    ],
    'purchase_return' => [
        'label' => 'Purchases Return',
        'nav'   => ['purchase_return'],
        'paths' => ['returns/purchase', 'return_purchase_pdf', 'payment/returns_purchase'],
    ],
    // Unified Return & Exchange: one Quick-Sale screen that returns items + sells
    // replacement/additional items + settles the net money in a single atomic action.
    // Launched from the Quick Sale Sales popup (no dedicated nav item); the backend
    // endpoint pos/exchange is the gated boundary. Defaults ON (opt-out).
    'exchange' => [
        'label' => 'Return & Exchange',
        'nav'   => [],
        'paths' => ['pos/exchange'],
    ],
    'adjustments' => [
        'label' => 'Stock Adjustment',
        'nav'   => ['adjustments'],
        'paths' => ['adjustment'],
    ],
    'transfers' => [
        'label' => 'Stock Transfers',
        'nav'   => ['transfers'],
        'paths' => ['transfers'],
    ],
    'accounting' => [
        'label' => 'Accounting',
        'nav'   => ['accounting'],
        'paths' => ['accounts', 'expense', 'deposit', 'transfer_money', 'CategoryExpense', 'CategoryDeposit'],
    ],
    'people' => [
        'label' => 'People (Customers / Suppliers / Users)',
        'nav'   => ['People'],
        'paths' => ['clients', 'providers', 'users', 'roles'],
    ],
    'projects' => [
        'label' => 'Projects',
        'nav'   => ['projects'],
        'paths' => ['projects'],
    ],
    'tasks' => [
        'label' => 'Tasks',
        'nav'   => ['tasks'],
        'paths' => ['tasks'],
    ],
    'hrm' => [
        'label' => 'HRM',
        'nav'   => ['hrm'],
        'paths' => ['employees', 'departments', 'designations', 'attendance', 'leave', 'payroll', 'holiday', 'office_shift', 'hrm'],
    ],
    'reports' => [
        'label' => 'Reports',
        'nav'   => ['reports'],
        'paths' => ['report'],
    ],
    'settings' => [
        'label' => 'Settings',
        'nav'   => ['settings'],
        'paths' => ['settings', 'currencies', 'warehouses', 'mail_setting', 'sms_setting', 'module', 'backup'],
    ],

    // ---- Newer capabilities (toggleable per shop by the super-admin) ----
    // Each gates real routes: the `paths` block the backend (the security boundary) and the
    // matching FEATURE_ROUTE_MAP entries in router.js block client-side navigation.
    'phone_scanner' => [
        'label' => 'Phone Scanner (Connect a phone)',
        'group' => 'mobile',
        'nav'   => ['connect_phone'],
        'paths' => ['mobile', 'scan', 'my/pairing-token', 'my/mobile-devices'],
    ],
    'shop_audit' => [
        'label' => 'Shop Audit',
        'nav'   => ['shop_audit'],
        'paths' => ['shop_audit'],
    ],
    'daily_alerts' => [
        'label' => 'Daily Alerts',
        'nav'   => ['daily_alerts'],
        'paths' => ['alerts'],
    ],
    'cash_register' => [
        'label' => 'Cash Register',
        'nav'   => ['cash_register'],
        'paths' => ['cash_register'],
    ],
    // AI Previous-Bill Scanner: photograph an old bill → Claude vision reads it →
    // structured line items the cashier reviews before adding to a sale/purchase.
    // Read-only extraction endpoint (no DB writes); cloud-only (needs internet).
    'bill_scanner' => [
        'label' => 'AI Bill Scanner',
        'nav'   => [],
        'paths' => ['bill_scanner'],
    ],
    'voice_assistant' => [
        'label' => 'AI Voice Assistant',
        'nav'   => [],
        'paths' => ['ai_assistant'],
    ],

    // ---- POS behaviours (UI-only gates, like credit_delete) ----
    // No nav/paths: these aren't menu sections or dedicated endpoints — they're inline POS
    // behaviours. The frontend hides/disables them via $featureOn() when the shop has them OFF.
    'payqr' => [
        'label' => 'Pay by QR',
        'nav'   => [],
        'paths' => [],
    ],
    'wholesale' => [
        'label' => 'Wholesale pricing',
        'nav'   => [],
        'paths' => [],
    ],
    'whatsapp_invoice' => [
        'label' => 'WhatsApp invoice',
        'nav'   => [],
        'paths' => [],
    ],
    'payment_proof' => [
        'label' => 'Payment proof photo',
        'group' => 'mobile',
        'nav'   => [],
        'paths' => [],
    ],
    'credit_sale' => [
        'label' => 'Credit / Udhaar sales',
        'nav'   => [],
        'paths' => [],
    ],

    // Mobile Activity monitor (Settings → Mobile Activity). The super-admin grants/denies this per
    // shop in Feature Control; when enabled the shop admin can see what each paired phone did.
    'mobile_monitor' => [
        'label' => 'Mobile Activity Monitor',
        'group' => 'mobile',
        'nav'   => ['mobile_activity'],
        'paths' => ['my/mobile-activity'],
    ],

    // Customer self-scan price-check ("see your bill"): a printed shop QR a customer scans to open
    // a price-check page on their own phone. Gates the Settings "Customer QR" panel (my/shop-qr);
    // the public /api/shop/* price endpoints also check this flag per shop. OFF by default-grant is
    // up to the super-admin in Feature Control.
    'customer_pricecheck' => [
        'label' => 'Customer QR price-check',
        'group' => 'mobile',
        'nav'   => ['customer_qr'],
        'paths' => ['my/shop-qr', 'my/customer-scans'],
    ],

];
