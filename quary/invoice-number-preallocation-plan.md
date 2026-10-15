# Elite POS — Real Invoice Numbers Offline (Number Pre-Allocation) — Build Plan

**Status:** Draft for approval. **Nothing built yet.**
**Rule:** build & verify on **test-pos** first; promote to `elite_pos` only on explicit approval.
**Grounded in:** `SalesController@getNumberOrder()` (line 1185), `PosController@create_pos_sale()` (line ~673) and `@sync_offline_sales()`, and the offline layer in `resources/src/offline/*` (see `offline-mode-build-plan.md` / `ham.md` Part 14).
**Depends on:** offline mode Phases 1–6 (already built on test-pos).

---

## 1. Goal (plain language)

Let a cashier's **offline** cash sale show its **real, final invoice number** at the moment of sale — not a provisional `OFFLINE-XXXX` — while guaranteeing **no two sales ever get the same number**, even across several offline devices.

---

## 2. Key fact that makes this easy: invoice numbers are already RANDOM

`getNumberOrder()` today does **not** produce a running sequence. It builds `«prefix»«random 5-digit»` (e.g. `SL_68326`) and retries until the number is unused for that company:

```php
$prefix = \App\Support\Tenant::refPrefix('SL');
do {
    $randomNumber = rand(10000, 99999);
    $code = $prefix . $randomNumber;
} while (\DB::table('sales')->tenant()->where('Ref', $code)->exists());
return $code;
```

**Consequences for this feature:**
- There is **no strict sequence to preserve** — numbers are already non-contiguous with gaps. So "reserving a block" does **not** fight an existing counter (this was the main risk I flagged; it's largely moot).
- The only rule we must keep is **uniqueness per company**. So pre-allocation = "hand the device a set of numbers that are already proven unique and marked reserved, so nothing else uses them."
- ⚠️ Capacity note: a 5-digit random space is **90,000 numbers per company** (`10000–99999`). Pre-reserving large blocks consumes that space and makes collisions/retries more likely over time. **We should widen the number width** (e.g. 6–8 digits) as part of this work so "huge amounts" of invoice numbers are actually available. (Decision needed — see §8.)

---

## 3. Design

### 3.1 New table — the reservation ledger
`invoice_number_reservations` (tenant-scoped via `BelongsToCompany`):

| column | purpose |
|--------|---------|
| `id` | pk |
| `company_id` | tenant |
| `Ref` | the reserved invoice number (e.g. `SL_680321`) |
| `device_id` | which device the block was handed to (tracking / refill) |
| `status` | `reserved` → `used` (or `expired`) |
| `reserved_at`, `used_at` | timestamps |

- **Unique index `(company_id, Ref)`** — the hard guarantee a number is reserved once.
- A number is "taken" if it exists in **`sales.Ref`** OR in this table with `status = reserved`.

### 3.2 Reserve endpoint (online)
`POST /api/pos/reserve_invoice_numbers` → `PosController@reserve_invoice_numbers`
- Body: `{ device_id, count }` (count capped, e.g. ≤ 1000 per call).
- In a transaction, generate `count` unique Refs (unique vs `sales.Ref` **and** the reservation table), insert them as `reserved` for this company + device, return the list.
- Server-authoritative: company from the auth token / tenant scope; the device never invents numbers.

### 3.3 Make `getNumberOrder()` reservation-aware (the only change to the live path)
One extra condition in the existing `do…while` so a normal (online) sale never grabs a number that's been reserved for a device:

```php
} while (
    \DB::table('sales')->tenant()->where('Ref', $code)->exists()
 || \DB::table('invoice_number_reservations')->tenant()->where('Ref', $code)->where('status','reserved')->exists()
);
```
Tiny, additive, behaviour-preserving for online sales (they just skip reserved numbers).

### 3.4 Offline sync honours the device-assigned number
- The offline sale payload already flows through `sync_offline_sales` → `create_pos_sale`. Add: if the payload carries a pre-allocated `Ref`, **use it** (instead of calling `getNumberOrder()`), and mark that reservation `used`. If it doesn't (e.g. pool was empty → provisional), fall back to `getNumberOrder()` as today.
- Idempotency is unchanged (the `client_uuid` unique key). A **unique index on `sales.(company_id, Ref)`** is added (guarded) so a reserved number can never be double-persisted even under a race.

### 3.5 Device side (`resources/src/offline/*`)
- New IndexedDB store **`numberPool`** (the reserved numbers) + a persistent **`device_id`** (a UUID minted once and cached).
- **Refill while online:** when the pool drops below a threshold (e.g. < 100), call the reserve endpoint for another block; also refill on login/reconnect.
- **Offline sale:** pop the next number from the pool → that becomes the sale's real `Ref`, shown on the receipt immediately. Decrement the pool.
- **Pool empty offline:** fall back to the current **provisional** flow (`OFFLINE-XXXX`) — never invent a number. (Or block — see §8.)
- Surface "invoice numbers remaining" next to the offline badge so staff know their runway.

---

## 4. Edge cases

| Case | Handling |
|------|----------|
| Two devices both offline | Each uses **its own reserved block** → numbers are disjoint → no collision. |
| Pool empties mid-outage | Fall back to provisional `OFFLINE-XXXX` (assigned real number on sync) — no invented numbers. |
| Reserved numbers never used | Left as **gaps** (already normal with random numbering), or a periodic cleanup marks stale `reserved` rows `expired` and frees them. |
| Race at sync | `sales (company_id, Ref)` unique index + `client_uuid` idempotency prevent any double-use. |
| Number space exhaustion | Widen Ref width (§2 / §8) so the space is large enough for the business's volume. |

---

## 5. Build phases (all on test-pos first)

1. **Backend:** migration for `invoice_number_reservations` (+ guarded unique index on `sales (company_id, Ref)`); `reserve_invoice_numbers` endpoint; make `getNumberOrder()` reservation-aware; make `create_pos_sale()` accept a pre-allocated Ref; mark reservation `used` on sync. Verify with a rolled-back DB test.
2. **Frontend:** `numberPool` store + `device_id`; refill logic (threshold + on reconnect); offline sale pops a real number; "numbers remaining" indicator; provisional fallback when empty.
3. **Widen Ref width** (if approved) so enough numbers exist.
4. **Full test** (below) on test-pos, then promote on approval.

---

## 6. Testing checklist

- Reserve a block → rows appear as `reserved`; online sale skips reserved numbers.
- Offline sale (pool has numbers) → receipt shows a **real** `SL_xxxxxx`; on sync it persists with that exact Ref, reservation → `used`, no duplicate.
- Two simulated devices, overlapping offline sales → all sync, **zero duplicate Refs**.
- Pool empty offline → provisional fallback → real number on sync.
- `client_uuid` idempotency still holds (re-upload = duplicate, not a second sale).
- Reserved-but-unused numbers don't block anything (gaps only).

---

## 7. Risk assessment

- **Low–medium.** The only touch to the live sale path is one extra `OR … reserved` condition in `getNumberOrder()` (additive) and an optional Ref width change. The heavy logic (reservation ledger, pool, sync-honours-Ref) is new code alongside the existing offline layer, which is already isolated and unpromoted.
- Because numbers are already random/gappy, we are **not** changing any ordering guarantee customers rely on.

---

## 8. Open questions before build

1. **Ref width:** widen from 5 digits (90k numbers/company) to **6, 7, or 8 digits** so large volumes are available? (Recommended: 7–8.) New offline numbers would be wider than legacy ones — acceptable?
2. **Block size & refill threshold:** default reserve **500** per block, refill when **< 100** left — OK?
3. **Pool-empty behaviour offline:** fall back to **provisional** (recommended) or **block the sale** until reconnect?
4. **Device identity:** a per-browser `device_id` (auto UUID) is fine, or do you want it tied to a named till/register?
5. **Unused reservations:** leave as gaps (simplest) or add a cleanup that expires stale reserved numbers after N days?
