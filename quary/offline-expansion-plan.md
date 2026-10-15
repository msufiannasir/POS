# Offline Expansion Plan — from "sell + restock" toward full offline coverage

**Today:** offline works for **Quick Sale (cash)** + **Create Purchase** + **Pending Sync**.
Everything else needs the live database.
**Goal:** expand offline coverage feature-by-feature (Option 2), on a path toward as-close-to-
full offline as is sensible (Option 3).
**Rule:** built/verified on **test-pos first**, then promoted to elite_pos. Each phase needs a
manual in-browser test on the shop PC (the Claude cloud browser cannot reach localhost).

---

## The 3 hard problems that must be solved ONCE (shared infrastructure)

These are why "make everything offline" is a real project, not a checkbox. Build these first;
every later feature reuses them.

1. **ID remapping (the linchpin).**
   Create a client/product offline → it has no real database id yet. If an offline **sale**
   then uses that new client/product, the sale references a *temporary* id. On sync the server
   assigns the real id and the client must rewrite every queued reference. Without this,
   offline master-data creation is impossible.
   → Build: temp client-side ids (uuid/negative), a server "create returns real id" contract,
   and a client-side reference-rewriter in the sync engine.

2. **Edit/delete conflict resolution.**
   Inserts are easy (append + dedupe by client_uuid — already proven). **Edits/deletes** are
   hard: two devices change the same product offline → whose wins? Need a version/updated_at
   check, a last-write-wins default, and a **conflict log** surfaced on the Pending Sync page
   so staff can review overrides.

3. **Generic offline outbox + read cache.**
   Today each screen hand-rolls its caching. Generalize into: one outbox store for any
   `{entity, op, client_uuid, base_version, payload}`, one warmup that caches each module's
   list/reference data, and one "read from cache when offline" helper. Then adding a feature =
   config, not new plumbing.

**Effort: XL (multi-week).** This is the foundation for all phases below.

---

## Phased rollout (after the shared infra)

Ordered easy→hard. Each phase is independently shippable and testable.

### Phase 1 — Insert-only transactions  ·  L  ·  low risk
These only ADD rows that reference EXISTING entities — no edit conflicts, minimal remapping.
Reuse the exact idempotent sync pattern already proven for sales/purchases.
- Sale Returns, Purchase Returns
- Quotations
- Stock Adjustments, Transfers
- Expenses, Deposits
- Extra Payments (sale/purchase)

### Phase 2 — Master-data CREATION  ·  L–XL  ·  needs problem #1
Create new records offline and use them immediately in offline sales/purchases.
- New Client, New Supplier
- New Product (+ Category / Brand / Unit)
- Proves the ID-remapping infra end to end (create product offline → sell it offline → sync).

### Phase 3 — Master-data EDIT / DELETE  ·  XL  ·  needs problem #2
- Edit/delete Product, Client, Supplier, Category, Brand, Unit
- Price/stock-alert edits, etc.
- First real use of conflict resolution + the conflict log.

### Phase 4 — Offline READ views  ·  M–L  ·  caching-heavy
Let staff *look things up* offline (read-only), with an "as of last sync" banner.
- Product list + stock levels, People list, Recent sales/purchases
- Today's cash-sales summary (computed from the outbox + cache)

### Phase 5 — Limited reports & dashboard  ·  M  ·  honest scope
- ONLY what's computable from cached data (e.g. today's till totals).
- **Full historical/aggregate reports stay online-only** — they need the whole database;
  replicating that to every browser is impractical and unsafe. This is a deliberate ceiling.

---

## Recommended to stay ONLINE-ONLY (do NOT make offline)

Not worth the risk/effort, and mostly irrelevant at the till:
- Settings, Users & Roles/Permissions, super-admin, company/domain management
- Payment-gateway / SMS / mail configuration, backups, updater
- HRM payroll calculation, full historical reports

Reason: security-sensitive, high conflict risk, low value offline. "Full mirror of *everything*"
is not the right goal — **"everything a shop needs while the connection is down"** is.

---

## Reality check (cost & sequencing)

- **Shared infra (XL)** must come first — it's the bulk of the work.
- Then **Phase 1 (L)** delivers the most value for least risk (more transaction types offline).
- **Phases 2–3 (XL each)** are where full offline gets genuinely hard (remapping + conflicts).
- **Phases 4–5 (M–L)** round it out.
- Rough order-of-magnitude: this is a **multi-month** program, not a few days.
- Every phase needs a real-browser test on the shop machine (my cloud browser can't reach
  localhost), so we verify each phase before moving on.

## Suggested first step
Build the **shared infra + Phase 1** together as the first milestone (it makes returns,
quotations, adjustments, transfers, expenses, deposits all work offline and lays the
foundation for everything after). Then reassess before the harder Phase 2–3 work.
