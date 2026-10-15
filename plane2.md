# plane2.md — Feature Checklist (Doc 2) vs. Techsols POS

**Source:** Google Doc "Core POS Features Document".
**This is a review, not code.** Columns: **Doc said** = what the doc claimed · **We HAVE** = reality in Techsols POS.
Status: ✅ have · ⚠️ partial · ❌ don't have.

> ⚠️ The doc got several things wrong about us — we actually **have** Offline mode, Multi-warehouse/Multi-site, and Employee reports. Corrected below.

---

## Quick answer

**We already HAVE (strong points):**
1. Billing / POS / Quick Sale + barcode scan.
2. Discounts (line + order level) — fuller than doc said.
3. Sales & purchase returns.
4. Role-based logins (cashier/admin) + permissions.
5. Stock tracking, low-stock alerts, product variants, barcode printing.
6. Customer database + purchase history + credit/udhaar (dues).
7. Reports: sales, purchases, profit & loss, stock, **per-employee**, customers.
8. **Multi-warehouse + multi-site (super-admin)** + inter-warehouse transfers.
9. **Offline mode (offline-first)** + cloud sync + backups.
10. Web/desktop (PWA) access, auto-logout, offline PIN lock.
11. Built-in accounting (expenses, deposits, accounts, money transfer).

**We DON'T HAVE (gaps):**
1. True voids (only delete) & dedicated QR-pay.
2. Batch / expiry tracking.
3. Loyalty points.
4. Dedicated tax report.
5. Native mobile app (we're a PWA, not a store app).
6. Activity/audit log.
7. Data-at-rest encryption.
8. E-commerce & external accounting integrations (limited).
9. AI predictions, image recognition, voice search, WhatsApp.

### Gaps explained in simple shop language

1. **True voids & QR-pay** — "Void" = cancel a bill *with a record of why* (we can only delete, which leaves no trace). "QR-pay" = customer scans a QR to pay from their phone (JazzCash/Easypaisa style) — not built in.
2. **Batch / expiry tracking** — Can't track expiry dates or batch numbers. Can't warn "this stock expires next month." Fine for hardware/electronics; needed for grocery/pharmacy.
3. **Loyalty points** — No "earn points on each purchase, redeem later" rewards for regular customers.
4. **Dedicated tax report** — We *do* calculate tax on bills, but there's no single ready-made "total tax collected this month" report for the tax office (FBR).
5. **Native mobile app** — No download from Play Store / App Store. Ours runs in the browser (installable = PWA), but not a true mobile app.
6. **Activity / audit log** — No "who did what and when" history — e.g. which staff deleted a bill, changed a price, or gave a big discount. Can't trace it.
7. **Data-at-rest encryption** — The saved database file isn't scrambled/locked. Passwords are protected and the connection is secure, but if someone copied the raw database file, the data inside isn't encrypted.
8. **E-commerce & accounting integration** — Doesn't auto-connect to an online store (website/Shopify) or outside accounting software (QuickBooks). Our own built-in accounting works; linking to *external* systems doesn't.
9. **AI / image recognition / voice search / WhatsApp** — No smart extras: AI to predict sales, scan a product by photo, search by voice, or auto-send bills/reminders on WhatsApp.

---

## Full mapping table

| Category | Feature | Doc said | We HAVE | Note |
|----------|---------|----------|---------|------|
| Sales | Billing | full | ✅ | POS / Quick Sale / Sales |
| Sales | Discounts | partial | ✅ | line + order-level discounts |
| Sales | Returns | full | ✅ | sale & purchase returns |
| Sales | Voids | not | ⚠️ | delete sale exists; no true "void" |
| Sales | Barcode scan + auto item | yes | ✅ | |
| Payment | Multiple payment methods | yes | ✅ | cash/card/accounts |
| Payment | QR code pay | verify | ❌ | not built |
| Payment | Thermal receipt (Urdu+Eng) | partial | ⚠️ | printing ✅ English; **Urdu ❌** |
| Users | Separate logins (cashier/admin) | full | ✅ | roles + permissions |
| Inventory | Stock tracking | partial | ✅ | `product_warehouse`, manage_stock |
| Inventory | Low-stock alerts | partial | ✅ | `stock_alert` + dashboard + report |
| Inventory | Batch / expiry | not | ❌ | not tracked |
| Inventory | Product variants | yes | ✅ | `is_variant` |
| Inventory | Barcode generation | yes | ✅ | Print Labels |
| Customer | Customer DB + history | yes | ✅ | clients + reports |
| Customer | Loyalty points | not | ❌ | not built |
| Customer | Credit sales (udhaar) | verify | ✅ | due = GrandTotal − paid |
| Reports | Daily / monthly sales | yes | ✅ | |
| Reports | Employee performance | not | ✅ | **Users Report (per-staff)** — doc wrong |
| Reports | Tax reporting | not | ⚠️ | tax tracked (`TaxNet`), no dedicated tax report |
| Multi-loc | Branch management | not | ✅ | **multi-warehouse + multi-site** — doc wrong |
| Multi-loc | Centralized dashboard | not | ✅ | super-admin "Select Site" / All Sites |
| Multi-loc | Inter-warehouse transfers | yes | ✅ | Transfers |
| Cloud | Web access | yes | ✅ | |
| Cloud | Offline mode | absent | ✅ | **offline-first** — doc wrong |
| Cloud | Mobile app | absent | ⚠️ | PWA (installable), no native app |
| Cloud | Backups | local only | ✅ | local + cloud sync |
| Security | Access controls | yes | ✅ | permissions |
| Security | Auto-logout | yes | ✅ | + offline PIN lock |
| Security | Activity logging | not | ❌ | no audit log (see plane1.md) |
| Security | Encryption | not | ⚠️ | HTTPS + hashed pwd + signed sync; no at-rest DB encryption |
| Integrations | Payment gateway | partial | ⚠️ | Stripe |
| Integrations | E-commerce | limited | ❌ | not built |
| Integrations | Accounting integration | limited | ⚠️ | built-in accounting ✅; external integration ❌ |
| Emerging | AI predictions | not | ❌ | |
| Emerging | Image recognition | not | ❌ | |
| Emerging | Voice search | not | ❌ | |
| Emerging | WhatsApp integration | not | ❌ | planned (see plane1.md digest) |

---

**Bottom line:** Techsols POS is **stronger than the doc claims** — we already have Offline mode, Multi-warehouse/Multi-site, Employee reports, and full discounts/returns. Real gaps worth building: **batch/expiry, loyalty points, true voids, tax report, activity log, WhatsApp/AI** — several overlap with plane1.md.



Techsols POS — Simple Feature Review

1. Features we already have

- Sales and billing: Create bills, scan barcodes, apply discounts, and process returns.
- Payments: Accept cash, card, and customer credit (udhaar).
- Stock management: Track stock, receive low-stock alerts, manage product variants, and print barcodes.
- Customer management: Save customer details and view their purchase history.
- Reports: View sales, purchases, profit and loss, stock, customer, and employee reports.
- Multiple branches: Manage multiple warehouses and sites from a centralized dashboard.
- Offline working: Continue working offline and synchronize data with the cloud.
- Security: Separate user accounts, permissions, automatic logout, and offline PIN protection.
- Accounting: Manage expenses, deposits, accounts, and money transfers.

2. Features that need improvement

- Bill cancellation: We can delete a sale, but we need proper cancellation records showing who cancelled it and why.
- Urdu receipts: English receipt printing works, but Urdu printing is not supported yet.
- Tax reports: Tax is calculated on bills, but a dedicated tax summary report is missing.
- Mobile app: The system works as an installable web app (PWA), but it does not have a native Android or iOS app.
- Security: We need an activity log and database encryption to improve tracking and data protection.
- Integrations: Stripe payment integration exists, but external accounting and e-commerce integrations are limited or missing.

3. Features we do not have yet

- Product batch and expiry-date tracking.
- Customer loyalty points and rewards.
- QR code payments such as JazzCash or Easypaisa.
- Automatic connection with online stores.
- AI-based sales predictions.
- Product recognition using images.
- Voice-based product search.
- WhatsApp messages for bills and reminders.
