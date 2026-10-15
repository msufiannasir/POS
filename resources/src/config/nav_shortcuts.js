/*
|--------------------------------------------------------------------------
| Global navigation shortcuts ("go to section" / "go to item")
|--------------------------------------------------------------------------
| Per-key Ctrl style (perKeyCtrl = true, the current mode):
|   - Ctrl+<SECTION key>              -> open the section directly (NO leader)
|   - Ctrl+<SECTION key> for a parent -> a sub-menu popup appears; press an ITEM
|                                        key (plain) to open it, or pause to land
|                                        on the section itself
|   e.g.  Ctrl+D       -> Dashboard
|         Ctrl+N ...   -> (Accounting is remapped to Ctrl+J, see below)
|         Ctrl+J e     -> Accounting -> Create Expense   (Ctrl+J, then plain e)
|
| Browser-reserved combos that a web page CANNOT intercept: Ctrl+T (new tab),
| Ctrl+N (new window), Ctrl+W (close tab). The three sections that would have
| used those keys are therefore REMAPPED to safe combos:
|     Transfers  t -> ;   (Ctrl+;)   // every free LETTER is taken by the browser
|     Accounting n -> j   (Ctrl+J)   // (T/N/W/F) or the Quick Sale page (P/I/X/Q)
|     Settings   w -> g   (Ctrl+G)   // Settings uses Ctrl+G; Transfers took Ctrl+;
| Every other section keeps its natural letter (Ctrl+D, Ctrl+P, Ctrl+S, ...).
| ITEM keys inside a popup stay PLAIN (no Ctrl). The Ctrl+<key> default (print,
| save, bookmark, reload, ...) is suppressed via preventDefault on the app pages.
|
| To REVERT to the Ctrl+G leader-chord model, set `perKeyCtrl: false` (leaderCtrl
| stays true) AND restore the three keys above to t / n / w.
|
| This is a SEPARATE, static config — the single source of truth. Add / rename /
| rebind by editing ONLY this file (then rebuild). Sub-item keys are scoped to
| their section, so the same letter may repeat across sections. Top-level section
| keys must be unique. It does not affect the Quick Sale shortcuts
| (config/shortcuts.php); Ctrl+Q there = open Quick Sale, matching `q` here.
|
| Handled by views/app/index.vue:
|   - ignored while typing in an input / textarea / select
|   - press `?` to toggle the help overlay (shows the full nested map)
*/

export default {
  enabled: true,
  perKeyCtrl: true,       // <mod>+<section key> navigates directly (no leader). false => leader mode.
  defaultMod: "alt",      // per-key mode: default modifier for every section. "alt" => Alt+<key>. Can be "ctrl" / "alt" / "ctrlalt"; a section can override with mod:"...".
  leader: "g",            // (leader-mode only, when perKeyCtrl is false)
  leaderCtrl: true,       // (leader-mode only) arm with Ctrl+<leader> instead of a plain key
  leaderLabel: "Ctrl+G",  // (leader-mode only) how the leader is shown in the overlay
  ctrlLabel: "Alt+",      // per-key mode: chip/overlay prefix shown before each section key
  timeoutMs: 1200,        // window to press the SECTION key after the leader (leader-mode)
  sectionPauseMs: 15000,  // window to press an ITEM key before landing on the section
  helpKey: "?",
  shortcuts: [
    // TWO TIERS:
    //  • Top menus  -> plain Ctrl+<letter>  (the underlined accelerators)
    //  • Sub-items  -> Ctrl+Alt+<letter>    (mod:"ctrlalt")
    // Top and sub use SEPARATE modifier spaces, so a sub-item may reuse a top
    // letter (e.g. Ctrl+P = Purchases, Ctrl+Alt+P = All Purchases). Ctrl+Alt
    // never clashes with the browser, so sub-items use their natural letters.

    // ---- Tier 1: top menus (plain Alt) ----
    // `menu:` = this Alt+key OPENS the dropdown (keyboard nav: ↑/↓ + Enter), handled
    // in TopMenu.vue. Entries WITHOUT `menu` navigate straight to their page.
    { key: "d", label: "Dashboard",  path: "/app/dashboard" },
    { key: "a", label: "Alerts",     path: "/app/daily_alerts" },   // Alt+A (direct)
    { key: "s", label: "Sales",      path: "/app/sales/sale",            menu: "sale" },       // Alt+S opens Sales menu
    { key: "p", label: "Purchases",  path: "/app/purchases/list",        menu: "purchase" },
    { key: "u", label: "Products",   path: "/app/products/list",         menu: "product" },
    { key: "r", label: "Reports",    path: "/app/reports/sales_report",  menu: "report" },
    { key: "g", label: "Settings",   path: "/app/settings/System_settings", menu: "setting" },
    { key: "q", label: "Quotation",  path: "/app/quotations/list",       menu: "quotation" },

    // ---- Tier 2: sub-items (Ctrl+Alt) ----
    // Sales  (Quick Sale is Ctrl+S above)
    { key: "c", mod: "ctrlalt", label: "Create Sale",      path: "/app/sales/store" },
    { key: "s", mod: "ctrlalt", label: "All Sales",        path: "/app/sales/list" },
    { key: "o", mod: "ctrlalt", label: "POS",              path: "/app/pos" },
    { key: "h", mod: "ctrlalt", label: "Shipments",        path: "/app/sales/shipment" },
    { key: "n", mod: "ctrlalt", label: "Sales Return",     path: "/app/sale_return/list" },

    // Purchases
    { key: "e", mod: "ctrlalt", label: "Create Purchase",  path: "/app/purchases/store" },
    { key: "p", mod: "ctrlalt", label: "All Purchases",    path: "/app/purchases/list" },
    { key: "i", mod: "ctrlalt", label: "Import Purchases", path: "/app/purchases/import_purchases" },
    { key: "k", mod: "ctrlalt", label: "Purchase Return",  path: "/app/purchase_return/list" },

    // Products
    { key: "a", mod: "ctrlalt", label: "Create Product",   path: "/app/products/store" },
    { key: "u", mod: "ctrlalt", label: "All Products",     path: "/app/products/list" },
    { key: "b", mod: "ctrlalt", label: "Print Labels",     path: "/app/products/barcode" },
    { key: "t", mod: "ctrlalt", label: "Count Stock",      path: "/app/products/count_stock" },
    { key: "y", mod: "ctrlalt", label: "Category",         path: "/app/products/Categories" },
    { key: "j", mod: "ctrlalt", label: "Brand",            path: "/app/products/Brands" },
    { key: "x", mod: "ctrlalt", label: "Unit",             path: "/app/products/Units" },

    // Quotation
    { key: "f", mod: "ctrlalt", label: "Create Quotation", path: "/app/quotations/store" },
    { key: "q", mod: "ctrlalt", label: "All Quotations",   path: "/app/quotations/list" },
  ],
};
