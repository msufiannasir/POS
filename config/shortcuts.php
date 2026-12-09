<?php

/*
|--------------------------------------------------------------------------
| Quick Sale — keyboard shortcuts (master / system defaults)
|--------------------------------------------------------------------------
| This is the single source of truth for the DEFAULT shortcut definitions
| shared by every company. Company- and user-specific changes are NOT stored
| here — they live as rows in the `quick_sale_shortcuts` table and are merged
| on top of these defaults by App\Services\ShortcutService.
|
| Effective resolution order (later wins):
|     config defaults  ->  company overrides  ->  user overrides
|
| To add a new shortcut action later: add it to `defaults`, `actions` and
| `labels` below. No code changes are required elsewhere — the service, API,
| UI and Quick Sale screen are all driven by this config.
*/

return [

    // Default key for each action (the fallback for every user/company).
    // NOTE: F5 / F11 / F12 are intentionally avoided (browser-reserved:
    // refresh / fullscreen / devtools). hold_bill uses F7 instead of F5.
    'defaults' => [
        'new_sale'        => 'F2',
        'product_search'  => 'F3',
        'customer_search' => 'F4',
        'hold_bill'       => 'F7',
        'held_bills'      => 'F6',
        'payment'         => 'CTRL+P',
        'confirm'         => 'ENTER',
        'cancel'          => 'ESC',
        // Global navigation shortcut — opens the Quick Sale page from anywhere
        // in the app (handled by the app shell layout, not the in-page dispatcher).
        'open_quick_sale' => 'CTRL+Q',
        // Toggles the "Invoice details" panel (walk-in customer / invoice fields).
        'invoice_details' => 'CTRL+I',
        // Focus a specific Invoice Details field (opens the panel if collapsed).
        // Alt combos avoid clashing with Copy (Ctrl+C) / Select-All (Ctrl+A) /
        // Print+Payment (Ctrl+P). Enter moves down the fields; Note+Enter = pay.
        'focus_customer_name' => 'CTRL+X',  // moved off ALT+C (now the "clear cart" shortcut); Ctrl+I also lands here
        'focus_phone'         => 'ALT+P',
        'focus_address'       => 'ALT+A',
        'focus_note'          => 'ALT+S',   // moved off ALT+N (now the "add customer" shortcut)
        // Opens the inline "+ New Customer" popup on the Quick Sale customer field.
        'new_customer'        => 'ALT+N',
        // Jumps to the payment Method dropdown (arrow ↑/↓ to change, Enter to confirm).
        'focus_method'        => 'CTRL+M',
        // Clears the current bill's cart items. Alt+C (per shopkeeper request).
        'clear_cart'          => 'ALT+C',
        // Discards the whole active bill tab (with confirmation). Alt+W (Ctrl+W can't be used —
        // the browser reserves it to close the tab and ignores the page's preventDefault).
        'discard_bill'        => 'ALT+W',
        // Send the last completed sale's invoice to the customer on WhatsApp.
        'send_whatsapp'       => 'ALT+I',
        // Open the Sales popup (search any sale → Print / Return / Ignore).
        'return_sale'         => 'CTRL+ALT+R',
    ],

    // Canonical action list (also defines display order in the management UI).
    'actions' => [
        'new_sale',
        'product_search',
        'customer_search',
        'hold_bill',
        'held_bills',
        'payment',
        'confirm',
        'cancel',
        'open_quick_sale',
        'invoice_details',
        'focus_customer_name',
        'focus_phone',
        'focus_address',
        'focus_note',
        'new_customer',
        'focus_method',
        'clear_cart',
        'discard_bill',
        'send_whatsapp',
        'return_sale',
    ],

    // Human-friendly labels for the management UI + validation messages.
    'labels' => [
        'new_sale'        => 'New Sale',
        'product_search'  => 'Product Search',
        'customer_search' => 'Customer Search',
        'hold_bill'       => 'Hold Bill',
        'held_bills'      => 'Held Bills',
        'payment'         => 'Payment',
        'confirm'         => 'Confirm',
        'cancel'          => 'Cancel',
        'open_quick_sale' => 'Open Quick Sale (global)',
        'invoice_details' => 'Invoice Details',
        'focus_customer_name' => 'Focus: Customer Name',
        'focus_phone'         => 'Focus: Phone',
        'focus_address'       => 'Focus: Address',
        'focus_note'          => 'Focus: Note',
        'new_customer'        => 'New Customer (popup)',
        'focus_method'        => 'Focus: Payment Method',
        'clear_cart'          => 'Clear Cart + Invoice Details',
        'discard_bill'        => 'Discard Bill (tab)',
        'send_whatsapp'       => 'Send invoice on WhatsApp',
        'return_sale'         => 'Return Sale (sales popup)',
    ],

    // Keys a user/company is allowed to bind. Anything outside this list is
    // rejected server-side. Stored/compared in NORMALISED form (uppercase,
    // no spaces, ARROW* / ENTER / ESC canonical, modifier combos as CTRL+X).
    'allowed_keys' => [
        'F2', 'F3', 'F4', 'F6', 'F7', 'F8', 'F9', 'F10',
        'ENTER', 'ESC', 'TAB',
        'ARROWUP', 'ARROWDOWN', 'ARROWLEFT', 'ARROWRIGHT',
        // Optional modifier combos (safe, non-reserved):
        'CTRL+ENTER', 'CTRL+D', 'CTRL+B', 'CTRL+Q', 'CTRL+P', 'CTRL+I', 'CTRL+X', 'CTRL+M', 'CTRL+W',
        'ALT+P', 'ALT+H', 'ALT+N', 'ALT+S', 'ALT+C', 'ALT+Q', 'ALT+I', 'ALT+A', 'ALT+W', 'ALT+R',
        'CTRL+ALT+R',
    ],

    // Never bindable — browser/system reserved. Rejected even if requested.
    'reserved_keys' => ['F1', 'F5', 'F11', 'F12'],
];
