# Techsols POS — Feature List

A running list of every feature. One line per feature: **name** — short description.
Toggleable features map to `config/features.php` (super-admin Feature Control); the rest are
built-in capabilities.

> To add a new feature, copy a line under the right section and fill it in.
> Format: `- **Feature name** — one-line description.`

---

## Core modules (toggleable sidebar sections)

- **Products** — manage products, brands, categories, units, stock count, barcodes.
- **Sales** — create/list sales, payments, convert quotes to sales, print/PDF invoices.
- **POS** — point-of-sale screen + POS settings (Quick Sale and Full POS).
- **Purchases** — record supplier purchases, payments, purchase PDFs.
- **Quotations (Estimates)** — quotes/estimates with PDF export.
- **Sales Return** — return sold items, refunds, return PDFs.
- **Purchases Return** — return purchased items to suppliers.
- **Stock Adjustment** — manual stock corrections (add/remove).
- **Stock Transfers** — move stock between warehouses.
- **Accounting** — accounts, expenses, deposits, money transfers.
- **People** — customers, suppliers, users, roles.
- **Projects** — project records.
- **Tasks** — task tracking.
- **HRM** — employees, departments, attendance, leave, payroll, shifts, holidays.
- **Reports** — all reports (sales, stock, profit, etc.).
- **Settings** — company settings, currencies, warehouses, mail/SMS, modules, backup.

## Newer capabilities (toggleable per shop)

- **Phone Scanner** — pair a phone to scan products into the open bill.
- **Shop Audit** — periodic shop health check with a 0–100 score.
- **Daily Alerts** — reorder / dues / big-discount / slow-stock alert panel.
- **Cash Register** — cash drawer / register tracking.
- **AI Bill Scanner** — photograph an old bill; AI reads it into line items.
- **Mobile Activity Monitor** — shop admin sees what each paired phone did.
- **Customer QR price-check** — printed shop QR lets customers see prices/bill on their own phone.

## POS behaviours (toggleable inline gates)

- **Pay by QR** — show shop's wallet/bank QR + amount at checkout; manual confirm.
- **Wholesale pricing** — thok rate by customer type or quantity break.
- **WhatsApp invoice** — send the invoice via a free wa.me link.
- **Payment proof photo** — capture a proof photo for non-cash payments.
- **Credit / Udhaar sales** — short/zero payment becomes a customer due.
- **Delete in Credit History** — show a Delete button on Credit History pages (sends to recycle bin).

## POS / Quick Sale extras

- **Quick Sale screen** — fast single-screen checkout with keyboard flow.
- **Inline "+ New Customer"** — add & select a customer without leaving Quick Sale (Alt+N).
- **Pay due (in Quick Sale)** — pay a customer's outstanding dues from the pending-credit popup.
- **Per-line discount + keep-stock** — per-line % discount and an option to not decrement stock.
- **Pay-by-QR: upload own QR image** — shops upload their own wallet QR image per method.
- **Payment proof: live camera** — in-app camera capture for proof photos.
- **Configurable shortcuts** — remappable Quick Sale/POS keyboard shortcuts (`config/shortcuts.php`).
- **Nav shortcuts** — `g` + section keyboard chords to jump around the app.
- **Invoice paper setting** — choose A4 / 80mm / 58mm receipt layout + font size.
- **Variable units** — sell by weight/volume (fractional quantities).

## Inventory & stock tools

- **Quick Add Stock** — add stock to a product in one click from the product list.
- **Reorder suggestions** — velocity-based reorder list with "create draft PO".
- **Stock mismatch check** — physical-count vs system-count reconciliation.
- **Stock Card (ledger)** — per-product in/out ledger with running balance.
- **Recycle bin** — restore deleted Sales, Purchases, and Products.

## Reports & insights

- **Dashboard** — sales/stat cards, timezone-correct totals.
- **Shop Audit report** — saved health checks (dues, payables, slow stock, cash, staff).
- **Daily Alerts panel** — real-time reorder/dues/discount/slow-stock cards.

## Access control & permissions

- **Per-user access control** — set a single user's module access via a hidden per-user role.
- **Group permissions / roles** — role-based access (Cashier role, etc.).
- **Owner feature-access toggles** — shop owner turns modules on/off (Settings → Feature Access).
- **POS access permission** — single `Pos_view` permission gates POS.

## Desktop app & offline

- **Offline-first POS** — full POS works with the database/server offline.
- **Offline PIN unlock** — unlock a cached session while offline.
- **Offline server spool + replay** — queue offline ops and replay them when back online.
- **Per-site desktop installer** — one `.exe` per shop (engine + data pack).
- **Desktop code self-updater (OTA)** — signed over-the-air code updates.
- **Desktop DB password** — per-site password for the shop's local database.
- **Per-device license keys** — one key = one PC (dormant/optional).
- **Desktop-only browser lock** — app only runs inside the licensed desktop shell.

## Two-way sync (cloud ↔ local)

- **Desktop → cloud sync** — local sales/products/stock push up to the cloud.
- **Live → local sync** — cloud-made sales, purchases, returns, transfers, payments flow down.
- **Two-way stock sync** — stock deltas sync both ways; "set stock to N" supported.
- **Multi-site sync** — `sync:all` for PCs hosting more than one shop.

## Super-admin / platform controls

- **Companies / Sites panel** — list, create, suspend, activate shops.
- **Feature Control** — toggle any feature per shop.
- **Branding panel** — upload platform logo/favicon/avatar.
- **Currency control** — set each shop's currency.
- **Per-site subdomains / custom domains** — `name.techsolsint.com` or a shop's own domain.
- **Site hard-delete / purge** — backup-first irreversible company wipe.
- **Installer publisher** — build on Windows and publish the `.exe` to the live panel.

## Mobile scanner companion

- **Phone pairing (QR)** — pair a phone via install-link + QR token.
- **Scan into open bill** — scanned items drop into the laptop's open Quick Sale.
- **Standalone cash checkout** — complete a cash sale from the phone alone.
- **LAN or cloud transport** — works over local Wi-Fi or the internet.

## UX / responsive

- **Responsive list tables** — all list pages scroll cleanly on tablet/phone.
- **Responsive POS** — POS screen stacks panels on small screens.
- **Responsive top nav + hamburger** — collapsing menu with hamburger dropdown.
- **Responsive Quick Sale** — Quick Sale cart becomes stacked cards on phones.
- **Graceful 403** — feature-gated pages redirect with a toast instead of an error.

---

## Add new features below

- **_Feature name_** — _one-line description._
