# WASEELA → Elite POS — Gap Analysis & Build Roadmap

**Source:** 5 screenshots + a ~4 min screen-recording of the legacy **WASEELA** desktop
pharmacy/medical-distribution POS (customer's current system).
**Target:** our **Elite POS** (Laravel 8 + Vue 2, multi-tenant).
**Date:** 2026-09-14
**Rule:** everything below is built/staged on **test-pos first**, then promoted to elite_pos.

WASEELA is a *pharmacy* system; its depth is in **batch/expiry, pack-based purchasing,
multi-tier pricing, patient/prescription, and reporting**. Elite POS is a general retail POS,
so most transactional basics overlap but the pharma-specific depth is missing.

---

## Legend
- **Have ✅** / **Improve 🔶** / **Missing ❌**
- Effort: **S** (~1–2 days) · **M** (~3–5 days) · **L** (1–2 weeks) · **XL** (multi-week project)

---

## Feature comparison (full)

| WASEELA feature | Status | Where in Elite POS / note |
|---|---|---|
| Sale save/delete/print, save & post | ✅ | `SalesController`, `PosController`, quick_sale.vue |
| Cash Sale vs Credit Sale (separate) | 🔶 | We track payment status, not a distinct credit flow + due date |
| Quotations | ✅ | Quotations module |
| Sale Return | ✅ | `SalesReturnController` |
| Purchases (supplier, godown, line disc) | ✅ | `PurchasesController`, Providers, Warehouses |
| Units: base/sale/purchase + variable units | ✅ | Product `unit_id/unit_sale_id/unit_purchase_id` |
| Item CRUD + restore (soft delete) | ✅ | Products CRUD |
| Tax on items | ✅ | Product `TaxNet`/`tax_method` |
| Multi-user login + roles | ✅ | Auth + roles/permissions |
| DB backup / integrity | ✅ | `BackupController` |
| Invoice numbering / reservation | ✅ | `InvoiceNumberReservation` |
| **Batch number tracking** | ❌ | none in models/migrations |
| **Expiry date + FEFO ("shortest expiry first")** | ❌ | none |
| **Show Batch Allocation** | ❌ | depends on batch/expiry |
| **Multiple sale price levels (Sale Price 1..N)** | ❌ | Product has single `price` |
| **Bonus / free qty on purchase** | ❌ | none |
| **GRN (Goods Receipt Note)** | ❌ | receiving is inline on purchase only |
| **Weighted average cost / Avg Price / RPP** | ❌ | single `cost` field |
| **Set/update sale price during purchase entry** | ❌ | none |
| **Per-pack GST + tax-inclusive breakdown** | 🔶 | we have tax, not full pack GST split |
| **Patient management + patient-wise invoices** | ❌ | we use generic clients |
| **Prescription / Visit labels** | ❌ | none |
| **Item Instruction (dosage) per sale line** | ❌ | none |
| **Item Associations / alternatives (substitutes)** | ❌ | none |
| **Refused / lost sales** | ❌ | none |
| **Salesperson per invoice** | ❌ | none (only created-by user) |
| **Aging Analysis (receivables)** | ❌ | none |
| **Edit Due Date / credit terms** | 🔶 | credit exists, no explicit due-date mgmt |
| **Customer Area / AreaWise** | ❌ | none |
| **Customer Category / category-wise pricing & reports** | ❌ | none |
| **Manufacturer field** | ❌ | we have Brand, not manufacturer |
| **Generic item name** | ❌ | none (key for pharma substitution) |
| **Alias / Local item name (multi-name search)** | ❌ | none |
| **Item Location (shelf)** | ❌ | none |
| **Transit stock (in-transit inventory)** | ❌ | none |
| **Reorder qty per item** | 🔶 | we have `stock_alert` only |
| **Bulk maintenance (change price/discount/reorder)** | ❌ | none |
| **Godown Preferences** | 🔶 | warehouses exist, no per-godown prefs |
| **Invoice profit-margin preview** | ❌ | not surfaced live |
| **Repeat last sale (populate last invoice)** | ❌ | none |
| **Sales reports: profit margin, hourly, monthly net, customer-category, day-wise profit** | 🔶 | we have reports; not these breakdowns |
| **Delivery Challan (DC) document** | ❌ | none |
| **Tax invoice / multiple print formats** | 🔶 | single invoice print |
| **Fiscalization (FBR e-invoice)** | ❌ | region-dependent legal requirement |
| **Keyboard-driven invoice (dozens of hotkeys, record nav)** | 🔶 | we added nav/quick-sale shortcuts; far fewer |
| **Periodic inventory mode** | ❌ | we are perpetual only |

---

## Phased build roadmap

Ordered by dependency and business impact. Each phase is independently shippable.

### Phase 0 — Product data enrichment  ·  **M**  ·  *quick win, unblocks pharma search*
Add to `products`: `generic_name`, `manufacturer_id` (or free text), `alias_name`/`local_name`,
`item_location`, `reorder_qty`, `pack_description`. Extend product form + search to match on
alias/generic. Low risk, high daily value for pharmacy staff.

### Phase 1 — Batch & Expiry tracking + FEFO  ·  **XL**  ·  🔴 *the make-or-break project*
The biggest gap; touches purchase → stock → sale.
- New `product_batches` table (product_id, warehouse_id, batch_no, expiry, qty, cost).
- Capture batch + expiry on **purchase** lines; stock lands per-batch.
- **FEFO allocation** on sale (shortest-expiry-first), with manual batch override ("Show Batch Allocation").
- Expiry reports (near-expiry, expired), block/warn selling expired stock.
- Migrate existing `product_warehouse` stock into a default batch.
> Scope this as its own mini-project with its own plan doc; everything pharma leans on it.

### Phase 2 — Purchasing depth  ·  **L**  ·  🔴
- **GRN** (goods receipt note) as a receive step.
- **Bonus / free qty** per line (affects stock, not cost).
- **Weighted average cost** across batches (Avg Price / RPP).
- **Set sale price during purchase entry** (auto-suggest margin).
- Per-pack **GST** split + tax-inclusive totals to match WASEELA purchase grid.

### Phase 3 — Multi-tier pricing  ·  **L**  ·  🔴
- Multiple **sale price levels** (retail / wholesale / price 1..N) per product.
- **Customer category** + category-wise default price level.
- **Bulk maintenance**: change price / change discount / change reorder qty across items.

### Phase 4 — Pharmacy sales features  ·  **L**  ·  🟠
- **Patient** entity + patient-wise invoice history ("populate last invoice").
- **Item Instruction (dosage)** per sale line.
- **Prescription / visit labels** print.
- **Item associations / alternatives** (suggest substitutes when out of stock).
- **Refused sales** capture (demand you couldn't fulfil).
- **Salesperson** per invoice + salesperson reports.

### Phase 5 — Credit & receivables  ·  **M**  ·  🟠
- Distinct **Cash vs Credit** sale flow with **due dates** / terms.
- **Aging analysis** report (30/60/90).
- Customer **ledger** + **Area** grouping.

### Phase 6 — Reporting depth  ·  **M**  ·  🟠
- Invoice-wise **profit margin** (+ live margin preview on the sale screen).
- **Hourly** sales graph, **monthly net sales**, **day-wise profit**, **customer-category-wise**.

### Phase 7 — Documents & compliance  ·  **M–L**  ·  🟢 (region-dependent)
- **Delivery Challan (DC)** + multiple invoice/tax-invoice print formats.
- **Fiscalization (FBR e-invoice)** integration — only if legally required for these customers.

### Phase 8 — Power-user UX & inventory modes  ·  **M**  ·  🟢
- Expand keyboard-driven invoicing (record nav, more hotkeys) toward WASEELA parity.
- **Transit stock**, **godown preferences**, optional **periodic inventory** mode.

---

## Suggested execution order
1. **Phase 0** (fast win) → 2. **Phase 1 batch/expiry** (foundation) → 3. **Phase 2 purchasing** →
4. **Phase 3 pricing** → 5. **Phase 4 pharmacy sales** → 6. **Phase 5 credit** →
7. **Phase 6 reports** → 8. **Phase 7 docs/compliance** → 9. **Phase 8 UX**.

Phases 1–3 are the ones that decide whether a pharmacy can actually switch off WASEELA.

## Open questions before committing
- Are the target customers **pharmacies specifically**, or general retail that happens to use WASEELA? (Decides how much of Phase 4 we build.)
- Is **fiscalization (FBR)** legally required for them? (Phase 7 priority.)
- Do they need **periodic inventory**, or is our perpetual model fine?
