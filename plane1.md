# plane1.md — Build-Ready Spec (Shopkeeper Survey → Features)

**Source:** Google Doc "Survey Design for Shopkeeper Business Problems".
**This is a PLAN (tables to build from), not code.**
**Headline:** **Q5 is the most important** → it defines an **Owner "Daily Alerts"** panel ("what do I need to KNOW today"). Most of its data already exists in Techsols POS.

Legend: ✅ have · ⚠️ partial · ❌ build new · Effort = S(small) / M(medium) / L(large).

---

## 0. Simple summary (plain language)

**Features we already HAVE in our POS:**
1. Low-stock alert — tells you what to order today.
2. Customer udhaar (dues) — who owes you money.
3. Profit & Loss report — your real profit.
4. Best-selling products — what sells most.
5. Sales, purchase & return reports.
6. Per-staff report — what each worker sold.
7. Works offline + syncs to cloud (see your shop from anywhere).

**Features we can ADD:**
1. One "Daily Alerts" screen — everything you need to know today in one place.
2. Slow-moving / dead stock — items not selling (money stuck).
3. Cash drawer check — match counted cash vs system (catch cash gaps).
4. Discount alerts — warns on too-big or unusual discounts.
5. Staff activity log — track changes/returns to catch misuse.
6. Daily WhatsApp/email summary — see your shop while you're away.
7. Auto reorder suggestions + auto due reminders to customers.

---

## 1. ⭐ Q5 — Daily Alerts: build table

| # | Alert | Status | Existing data source (real columns) | What to build | Effort |
|---|-------|--------|--------------------------------------|---------------|--------|
| 1 | **Reorder today** (low stock) | ✅ | `product_warehouse.qte` ≤ `products.stock_alert` (where `manage_stock=1`) — already on Dashboard & `count_quantity_alert` | Reuse as-is; add "suggested qty" column | S |
| 2 | **Inventory gaps** | ⚠️ | `product_warehouse.qte` (system) vs Count Stock entries | Compare last physical count vs system qty → flag diffs | M |
| 3 | **Slow-moving / dead stock** | ❌ | `sale_details.product_id + date` (last sold) + `products.not_selling` flag | New report: "not sold in N days" + stock value tied up | M |
| 4 | **Customer credit dues** | ⚠️ | `sales.GrandTotal - sales.paid_amount` (due); `sales.payment_statut`; `clients` | New view: per-customer outstanding + overdue (age by `sales.date`) | S–M |
| 5 | **Unusual employee activity** | ⚠️ | `sales.user_id`, returns, `adjustments` per user (Users Report) | Anomaly flags (high voids/returns/discounts, odd hours) — needs audit log (table below) | L |
| 6 | **Irregular discounts** | ❌ | `sales.discount`, `sales.discount_percentage`, `sale_details.discount/discount_method` | Flag sales/lines where discount > threshold %; group by user | M |
| 7 | **Cash mismatch** | ❌ | `payment_sales.montant/Reglement/account_id` (no drawer table yet) | Needs cash-drawer register (table below): expected vs counted | L |

> **~60% already covered by data.** Quick wins: #1, #4, #6. New logic: #3, #7, and #5 (needs audit log).

---

## 2. New DB tables needed

| Table | Purpose | Key columns (proposed) | Used by |
|-------|---------|------------------------|---------|
| `cash_registers` | drawer open/close reconciliation | id, user_id, warehouse_id, opened_at, opening_cash, closed_at, expected_cash, counted_cash, variance, company_id | Alert #7 (cash mismatch) |
| `activity_logs` | audit trail of key actions | id, user_id, action, entity, entity_id, meta(json), ip, created_at, company_id | Alert #5 (employee activity), Q2 trust |
| `alert_settings` | per-shop thresholds | id, company_id, discount_max_pct, slow_days, due_overdue_days, cash_variance_tolerance | #3 #4 #6 #7 tuning |

> No new tables needed for #1, #2, #4, #6 — those reuse existing data. `clients` has **no balance column**; dues are computed from `sales` (keep it computed).

---

## 3. New API endpoints (backend)

| Endpoint | Returns | Feeds |
|----------|---------|-------|
| `GET /api/alerts/daily` | one JSON bundle of all 7 alert blocks (counts + top rows) | Daily Alerts panel + digest |
| `GET /api/reports/slow_moving?days=N` | products not sold in N days + stock value | Alert #3 |
| `GET /api/reports/customer_dues?overdue=N` | customers with outstanding/overdue | Alert #4 |
| `GET /api/reports/discount_outliers?pct=X` | sales/lines over discount threshold, by user | Alert #6 |
| `GET/POST /api/register/open`, `/close` | open/close drawer, compute variance | Alert #7 |
| `GET /api/activity-logs` | filtered audit log | Alert #5 |

---

## 4. New UI screens

| Screen | Where | Contents |
|--------|-------|----------|
| **Daily Alerts** panel | new top-level or Dashboard tab | 7 cards: Reorder, Inventory gaps, Slow-movers, Dues, Staff flags, Discount outliers, Cash variance — each a count + "view" drill-down |
| **Cash Register** | POS / Settings | open shift, close shift, counted-cash entry, variance result |
| **Audit Log** | Settings / Reports | table of actions, filter by user/date/action |
| **Daily Digest** (optional) | background job | morning WhatsApp/email = the Daily Alerts summary (answers Q1 "owner away", Q3 "detect fast") |

---

## 5. Other survey questions → feature table

| Q | Probes | Status | Build |
|---|--------|--------|-------|
| Q1 | worry when away 3 days | ✅ cloud+sync remote access | ⚠️ add **daily digest** |
| Q2 | numbers feel unreliable | ✅ full reports | ⚠️ add **audit log** + reconciliation |
| Q3 | how fast you detect a loss | ⚠️ reactive | ❌ Daily Alerts + digest = same-day |
| Q4 | repetitive manual tasks | ⚠️ | ❌ auto-reorder, scheduled reports, due reminders |
| Q6 | sales ok but profit low | ✅ **Profit & Loss** + **Inventory Valuation** | — |
| Q8/Q10 | biggest problem / switching | n/a | onboarding + existing import tools |

---

## 6. Suggested build order (phases)

| Phase | Build | Why first |
|-------|-------|-----------|
| **1** | Daily Alerts panel: Reorder (#1), Dues (#4), Discount outliers (#6), Slow-movers (#3) | reuse existing data → fast, high value |
| **2** | Cash-drawer register (#7) + `cash_registers` | biggest trust gap, net-new |
| **3** | `activity_logs` + staff anomaly flags (#5) + Audit Log UI | Q2 trust + Q5 |
| **4** | Inventory-gap alert (#2) + Daily Digest (WhatsApp/email) | automation (Q1/Q3/Q4) |

**Bottom line:** Phase 1 is mostly wiring existing data into one "what do I need to know today" screen; Phases 2–3 add the genuinely new pieces (cash register, audit log).

---

## 7. Alert message scenarios (when the POS should pop a message)

**Stock alerts**
1. Low stock — stock reached reorder level → "Order [item] today."
2. Out of stock — item quantity is zero.
3. Slow-moving — "Not sold in 30 days."
4. Stock mismatch found after physical count.
5. Negative stock — selling more than available.

**Money & customer alerts**
6. Customer udhaar crossed credit limit.
7. Customer payment overdue — "X owes you for N days."
8. Discount above allowed % on a sale.
9. Item sold below cost price (loss sale).
10. Cash drawer mismatch at shift close.

**Staff alerts**
11. Too many returns/voids by one worker.
12. Price or discount changed by staff.
13. Login at odd hours / new device.
14. Large expense entered.

**Daily / business alerts**
15. Daily sales summary (morning/evening).
16. Today's profit lower than normal.
17. Big single sale or new high.
18. Backup or cloud-sync failed.




Techsols POS — Simple Feature Plan (Plane 1)

1. What do we already have?

- Low-stock alerts: Shows which products need restocking.
- Customer dues (udhaar): Shows how much customers owe.
- Profit and loss reports: Helps the owner understand business profit.
- Best-selling products: Shows which products sell the most.
- Sales and purchase reports: Tracks sales, purchases, and returns.
- Employee reports: Shows how much each worker sells.
- Offline and cloud sync: Allows the POS to work offline and synchronize data with the cloud.

2. What new features do we want to add?

- Daily Alerts Dashboard: Shows important business information and warnings on one screen.
- Slow-moving stock: Identifies products that have not sold for a long time.
- Cash register checking: Compares the actual cash in the drawer with the amount recorded in the system.
- Discount alerts: Warns when an employee gives a discount above the allowed limit.
- Employee activity log: Records who changed prices, deleted sales, or processed returns.
- Daily WhatsApp/email summary: Sends the owner a daily business report.
- Automatic reorder suggestions: Suggests which products need restocking and how much to order.
- Automatic payment reminders: Reminds customers when their payments are overdue.
- Stock mismatch alerts: Identifies differences between physical stock and system records.

3. What is the development plan?

- Phase 1: Build the Daily Alerts Dashboard using existing data, starting with low-stock alerts, customer dues,   unusual discounts, and slow-moving products.
- Phase 2: Add cash register opening, closing, and cash difference calculations.
- Phase 3: Add employee activity logging and staff activity alerts.
- Phase 4: Add stock mismatch alerts and automated WhatsApp/email summaries.

4. What is the main benefit?

- Shop owners can identify problems more quickly.
- They can see which customers owe money.
- They can identify products that are not selling.
- They can detect unusual discounts and cash differences.
- They can monitor business activity even when they are away from the shop.





Daily WhatsApp/email summary: Sends the owner a daily business report.


 Good news — you're already set up for this. Here's the honest answer + the plan.

  ✅ Yes, we can do it — and the hard parts are already in place

  - The data is ready — our Daily Alerts already calculates everything (yesterday's sale, cash, dues, reorder, profit…).
  - The scheduler is already running — your app already runs daily jobs (backups, sync). So adding a "send every morning at 8am" job is   
  easy.
  - Email already works — your app already sends emails (invoices, password resets). So email needs almost no setup.
  - WhatsApp is the only part that needs an extra account (a WhatsApp message service).

  ---
  📧 Part A — Email daily summary (EASY — can build now)

  Plan:
  1. Add an "Owner email" + "send daily report" on/off setting (and what time).
  2. Create a scheduled job digest:send → runs every morning.
  3. It builds the summary (same numbers as the Alerts page) into a clean email.
  4. Sends it to the owner.
  5. (I can send a test email right now to confirm it works.)

  Effort: small. Mostly done — your email + scheduler already exist.

  ---
  💬 Part B — WhatsApp daily summary (doable — needs a WhatsApp service)

  WhatsApp isn't free-to-send like email — it needs an approved WhatsApp Business API provider (e.g. Meta Cloud API, Twilio, or a local   
  gateway like UltraMsg/Wati — some SMS gateways do WhatsApp too).

  Plan:
  1. You create an account with a WhatsApp provider and give me the API key + sender number.
  2. Add an "Owner WhatsApp number" setting.
  3. The same morning job also sends the summary text via the provider.
  4. (For official WhatsApp, the message "template" needs one-time approval by Meta — a day or two, your business does this.)

  Effort: the coding is small; the setup/approval of the WhatsApp account is the main work, and that's on your side.

  ---
  📋 What the daily report will include

  Yesterday's total sale • today so far • cash in drawer / any mismatch • who owes you (udhaar) • what to reorder • top profit items • any  big discounts or returns • staff flags.

  ⚠️ One important note — WHERE it runs

  - Best on the cloud server (it's always on, so 8am always fires). ✅
  - On the desktop app, it only works if that PC and the app are running at 8am — so for a reliable daily report, the cloud is the right  
  place.

  ---
  Suggested order

  1. Phase A: Email — I can build + test this now (quick win).
  2. Phase B: WhatsApp — once you've set up a WhatsApp provider account.
  3. Phase C: Options — choose time, daily/weekly, multiple recipients.

  Want me to build Phase A (email) now? And still pending from before: the test-data cleanup and the delete-with-return bug — say the word  on those too.



 --------- FBR Integration -----------


 What "FBR integration" means

  Every time we make a sale, our POS has to send that invoice to FBR (the government tax system) over the internet. FBR checks it, gives  back a special invoice number + a QR code, and we print that on the customer's receipt. That's the whole idea.

  What we need before we can do anything

  Think of it like getting keys before you can open a door. From FBR we need:

  1. Shop tax registration — the shop must be registered for sales tax (NTN + STRN).
  2. POS registration number — we register our POS machine on FBR's portal and they give us an ID.
  3. A token (password/key) — FBR gives us a secret key so our POS is allowed to talk to their system. First a test key, then a live key  after testing passes.

  👉 Without these 3 things from FBR, no coding can connect anything. This part is paperwork on FBR's website, not development.

  How it works once we have the keys

  1. Customer buys something → we hit "complete sale".
  2. Our POS quietly sends the invoice details to FBR.
  3. FBR replies with an official invoice number + QR code.
  4. We print that number and QR on the receipt.

  Two things to tell your senior specifically

  - It's a two‑part job: first FBR onboarding (registration + getting the key), then we connect it in our software. We can't start the  
  real connection until FBR gives us the key.
  - Our POS works offline, but FBR needs internet. So for offline sales, we'll hold the invoice and send it to FBR automatically once   
  internet is back. This fits our existing sync system.

  One‑line summary for your senior

  ▎ "To connect our POS with FBR: the shop must be registered with FBR and get a POS ID + a secret API key. Once we have that key, our  
  ▎ POS will automatically send every sale to FBR, get back an official invoice number + QR code, and print it on the receipt —
  ▎ including sending offline sales once the internet is back."