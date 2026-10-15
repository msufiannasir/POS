# AI Previous-Bill Scanner — Build Plan (Techsols POS)

**Status:** planned, not built · **Date:** Nov 16 2026
**Decisions locked:** Surfaces = Quick Sale + Full POS + Purchases · Added price = shop's catalog price · AI model = Claude Opus 4.8

---

## 1. What it does (the ask)

1. Cashier takes a photo of an old bill (or uploads an image).
2. AI (Claude vision) reads the bill — no separate OCR engine.
3. AI returns structured line items: product name, qty, price, discount, totals.
4. System matches each item to existing POS inventory.
5. Cashier reviews the extracted + matched rows (edit / pick / drop).
6. On confirm, all matched products are added to the current sale (or purchase).

**Core principle:** nothing is saved automatically. Extraction is read-only; rows only enter the cart after the cashier confirms, then flow through the normal save path.

---

## 2. Why Claude vision (not Tesseract/OCR)

A classic OCR engine returns raw text — you'd still parse "which number is qty vs price vs discount" with brittle regex per receipt layout. Claude **reads the bill and returns clean structured fields in one call**, and handles thermal receipts, skew, handwriting, and varied layouts far better. Opus 4.7+ has high-resolution vision (2576px long edge), which matters for small receipt text.

Trade-off: needs internet (cloud API) and costs ~1 vision call per scan. Accepted — gated per shop, online-only.

---

## 3. Architecture

```
Host surface (Quick Sale / POS / Purchases)
     │  camera (CameraCapture.vue) or file upload  → JPEG File
     ▼  POST /api/bill_scanner/extract   (multipart/form-data)
BillScannerController@extract
     │  base64 image → Claude Opus 4.8 (vision + structured output)
     ▼  returns JSON { items:[{name,qty,unit_price,discount,line_total}], totals }  ── NO DB WRITE
Frontend matches each item ↔ inventory (reuse existing product search)
     ▼  Review table: confident ✅ / ambiguous ⚠️ / no-match ❌, editable
Confirm → push rows through the host's existing "add to cart" seam
     ▼  normal sale/purchase save path (stock, wholesale, offline all unchanged)
```

---

## 4. Backend (build once, shared by all 3 surfaces)

### 4.1 Controller — `app/Http/Controllers/BillScannerController.php`
- `extract(Request $r)`
  - `authorizeForUser($r->user('api'), 'Pos_view', ...)`; stamp tenant/`company_id` like every other controller.
  - Validate the uploaded image (same multipart shape the `credit/attachments` uploader already uses).
  - Base64-encode → call Claude → return the structured JSON straight to the frontend.
  - **No DB writes.** Read-only.
- Claude call details:
  - Model: **`claude-opus-4-8`**.
  - Content: one image block + a prompt describing a bill.
  - **Structured output** — `output_config.format` with a `json_schema` (`strict`) so the model must return exactly:
    ```json
    {
      "currency": "PKR",
      "items": [
        { "name": "...", "qty": 2, "unit_price": 150, "discount": 0, "line_total": 300 }
      ],
      "subtotal": 0, "discount_total": 0, "grand_total": 0
    }
    ```
  - Response: return `items` + totals as JSON.

### 4.2 Transport / config
- `composer require anthropic-ai/sdk` (official Anthropic PHP SDK) — or raw `Http::` if we'd rather not add a dependency.
- `.env` → `ANTHROPIC_API_KEY=...` (cloud only).
- After `.env` change use **`config:clear`** (NOT `config:cache`) — avoids the in-request config-cache 500 race.

### 4.3 Route — `routes/api.php` (inside the existing `['auth:api','Is_Active']` group)
```php
Route::post('bill_scanner/extract', 'BillScannerController@extract');
```

### 4.4 Feature flag — `config/features.php`
One key gates all three surfaces. Register it in the Super-admin Feature Control catalog (26 → 27), **seeded OFF** for existing shops (enable per shop — "control by pay").
```php
'bill_scanner' => [
    'label' => 'AI Bill Scanner',
    'nav'   => [],
    'paths' => ['bill_scanner'],   // EnsureFeatureEnabled → 403 when the shop has it off
],
```

---

## 5. Frontend — reusable component

### 5.1 `BillScanner.vue` (new, shared)
- Wraps **`CameraCapture.vue`** (emits a JPEG `File` via `@captured`) + a file-upload fallback — mirrors the existing payment-proof photo flow.
- Posts the image to `bill_scanner/extract`.
- Renders the **Review table**:
  - per row: editable **qty** and **discount**; product-match dropdown.
  - match states: **✅ confident** (pre-selected) · **⚠️ ambiguous** (candidate dropdown) · **❌ no match** (skip or quick-create).
  - shows the scanned image beside the table for verification.
  - "matched N of M" summary + running total.
- Emits `@confirm(rows)` with the chosen matches. One component, dropped into all three hosts.

### 5.2 Per-surface wiring

| Surface | File | Match + add seam |
|---|---|---|
| **Quick Sale** | `resources/src/views/app/pages/sales/quick_sale.vue` | For each item: filter `products_pos` by name (reuse the `.includes()` logic in `search()`), then `SearchProduct(match)` → `Get_Product_Details()` → `add_product(code)`; row lands in the existing `details` array. |
| **Full POS** | `pos.vue` | Same pattern via its own search/add equivalents. |
| **Purchases (supplier bills)** | `create_purchase.vue` | Same `extract` backend; rows added to the purchase `details` (stock-in), not a sale. |

### 5.3 Gating
Every host wraps the entry button with:
```vue
<button v-if="$featureOn('bill_scanner')" @click="openBillScanner">Scan Bill</button>
```
Also hide when offline (extract needs internet; matching/adding stays local).

---

## 6. Pricing rules (locked)

- **Sales (Quick Sale + POS):** added lines use the **shop's current catalog price** (from `show_product_data` / cached `products_pos`). The bill's scanned price is shown greyed in the review table **for reference only** — old bills are often outdated.
- **Purchases:** default the purchase **cost** to the **bill's scanned number** (catalog price is meaningless for a supplier bill). *(Flag if you'd rather keep it reference-only here too.)*

---

## 7. Guardrails

- **Human-in-the-loop always** — nothing enters the cart until the cashier confirms the review table. Covers OCR mistakes on faded receipts.
- **Online-only** — button auto-hides on desktop/offline installs; only the extract call is online.
- **Privacy** — the bill image is sent to the Claude API; not stored unless we add an audit trail. One-line notice to shop owners.
- **Cost** — ~1 Opus 4.8 vision call per scan. If volume climbs, the model can later be made a per-shop setting (Sonnet 4.6 ≈ cheaper). Default stays Opus for accuracy.

---

## 8. Build order

1. **Backend:** `BillScannerController@extract` + route + `bill_scanner` feature key + SDK/key. Verify the Claude call returns clean structured JSON on a few sample bills.
2. **Shared component:** `BillScanner.vue` (camera + upload + review table + matching).
3. **Quick Sale** integration (primary surface) → verify end-to-end.
4. **Full POS** integration.
5. **Purchases** integration (supplier-bill path + cost pricing).
6. Register `bill_scanner` in Super-admin Feature Control (seeded OFF).

## 9. Rollout (standard recipe)

- Stage + verify on **test-pos** first, then **elite_pos** — backup-first.
- SPA rebuild must ship `js/main.min.js` (+ `login.min.js` + LICENSE) alongside bundles/manifests — the deploy gotcha.
- Feature stays **OFF** in prod until enabled per shop in Feature Control.

## 10. Effort estimate

- Backend: 1 controller + 1 route + 1 feature entry + SDK wiring — small.
- Frontend: 1 new shared component + 3 thin host integrations + 1 catalog registration — medium.
- No new DB tables, no migrations (extraction is read-only; adding to cart reuses existing paths).
