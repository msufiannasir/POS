# Implementation Report — Variable Quantity, Units & Inventory Conversion

> Deliverable required by the plan §17 (report before coding). Evidence-based on the
> actual Elite POS code paths. Implemented incrementally on **test-pos first**, then
> promoted to `elite_pos` on approval. Nothing here rewrites the existing unit/inventory engine.

## A. Existing functionality (confirmed in code)

| Capability | Where | Status |
|---|---|---|
| Unit-conversion engine (`base_unit`, `operator`, `operator_value`) | `units` table; `App\Models\Unit` (tenant-scoped via `BelongsToCompany`) | ✅ exists |
| Per-product stock/sale/purchase units | `products.unit_id / unit_sale_id / unit_purchase_id` | ✅ exists |
| Sale conversion + stock deduct | `PosController@store_sale_details`; `SalesController` (Create Sale) | ✅ exists |
| Purchase conversion + stock add | `PurchasesController` ~230-251 (`qte += qty ×/÷ operator_value`) | ✅ exists |
| Return conversion, uses ORIGINAL stored qty | `SalesReturnController` ~225-248 | ✅ exists (matches §15) |
| Fractional quantities | `product_warehouse.qte`, `sale_details.quantity`, `purchase_details.quantity` = `double` | ✅ DB-ready |
| Warehouse-specific stock | `product_warehouse` keyed by `warehouse_id` | ✅ exists (matches §13) |
| Keyboard decimal entry (Quick Sale) | `quick_sale.vue Verified_Qty` allows non-integers | ✅ partial |
| Money precision | `quick_sale.vue CaclulTotal` rounds GrandTotal to 2dp | ✅ exists |

The plan's "70–80% already there" estimate is accurate.

## B. Genuinely missing (the real work)

1. **Real derived-unit config** — every unit currently has `operator_value = 1` (1:1). Setting `1 L=1000 ML`, `1 Coil=100 M`, `1 Can=20 L` is **data/config using existing fields**, not new code. (§3, §4, §11)
2. **Decimal UX in Quick Sale** — the **+/- steppers are integer** and `decrement` floors at **1** (`quick_sale.vue`). Needs decimal-safe steppers. (§5)
3. **"Sell by Amount" mode** — net new, but **frontend-only**: `qty = amount / Unit_price`, then a normal cart line through the existing engine. No backend/stock change. (§6, §7)
4. **Unit label display** — surface `ShortName` in cart/receipt/reports. (§10)
5. **Precision/rounding rules** — define quantity precision (e.g. 3dp) for amount-mode division. (§14)

## C. Proposed changes (incremental, additive)

| # | File / layer | Change | DB? | Risk |
|---|---|---|---|---|
| 1 | data only | Configure derived units per company via existing Units admin | none | very low |
| 2 | `quick_sale.vue` | Decimal-safe steppers; decrement no longer hard-floors at 1; keyboard decimals preserved | none | low |
| 3 | `quick_sale.vue` | Add **Amount** field; `qty = amount / Unit_price` (rounded); feeds existing add/submit | none | low |
| 4 | `quick_sale.vue` + invoice/report views | Show `ShortName` beside quantities | none | very low |
| 5 | optional, deferred | `units.unit_type` column (weight/volume/length/count) config guard | 1 additive col | low — defer per §9 |
| 6 | consistency | Mirror the POS null-unit 1:1 fallback into Purchases/SalesReturn/SalesController | none | low |

## D. Database migrations
- **MVP: none.** Quantity columns are already `double`; conversion fields already exist.
- **Optional later:** one additive, nullable `units.unit_type` (guarded) — only if the dimension guard (§9) is wanted. Deferrable.

## E. Quick Sale UX
- **Quantity mode** (default): qty in the sale unit → `subtotal = qty × Net_price`. Decimals allowed.
- **Amount mode**: `Rs.` amount → `qty = amount / Unit_price` (to precision) → same cart line.
- **Decimal**: keyboard free entry; steppers decimal-safe.

## F. Test cases
1. **Oil (mandatory automated):** open 100 L @ Rs.500/L → 2 L ⇒ qty 2.000, stock 98.000 → Rs.100 ⇒ 0.200, stock 97.800 → Rs.250 ⇒ 0.500, stock 97.300. Assert DB values.
2. **Purchase:** 20 Cans @ 1 Can=20 L ⇒ stock +400 L.
3. **Return:** 0.200 L ⇒ stock +0.200 (stored qty, not reprice).
4. **Multi-tenant:** Company A cannot affect Company B; new rows get `company_id` (watch bulk `insert()`).
5. **Warehouse:** 2 L sale from Wh A leaves Wh B untouched.
6. **Precision:** `500/3` follows defined rounding; `0.200` never silent-rounds to 0/1.

## G. Risk summary
- **Multi-tenant:** low — units already scoped; watch bulk-insert `company_id` stamping.
- **Migration:** low/none for MVP; optional `unit_type` additive.
- **Backward compat:** safe — `operator_value=1` products unchanged; don't touch conversion math or `CaclulTotal` money precision; keep the null-unit fallback.

## H. Build order (per plan §16)
1. Audit unit/conversion code ✅ (this report)
2. Audit Quick Sale qty/pricing UX ✅ (this report)
3. Configure/test real conversion factors (data, per-company Units admin)
4. Decimal quantity UX  ← starting here
5. Quantity / Amount selling mode
6. Route calculated qty through the existing sale engine
7. Unit labels in cart/receipt/reports
8. Test purchases/sales/returns/adjustments/warehouse
9. Multi-company isolation
10. Full regression
