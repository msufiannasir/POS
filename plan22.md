# Techsols POS — Product Overview & Feature Plan


## Executive Summary

**Techsols POS is a complete Point-of-Sale and shop-management system that runs your whole
business from one screen — online or offline, on the web or as a desktop app — and keeps both
in sync automatically.**

It covers the full retail cycle (sell → stock → customer credit → payments → reports), is built
for the local market (udhaar/credit, thok/wholesale, WhatsApp invoicing, Easypaisa/JazzCash QR),
and is engineered so a shop **never loses a sale** — it keeps working when the internet or the
database is down.

This document presents every feature organised into **four priority tiers** so management and
clients can see, at a glance, what to lead with (**P1 Core**, **P2 Differentiators**) and what to
offer for depth (**P3 Modules**, **P4 Platform & Trust**).

| | |
|---|---|
| **One-liner** | Run your whole shop from one screen — online or offline. |
| **Built for** | Kiryana, mobile shops, hardware, auto-parts, wholesalers, pharmacies, retail, repair shops, multi-branch. |
| **Delivery** | Cloud web app · Offline PWA · Desktop app (local DB) — all synced. |
| **Stand-out strengths** | True offline mode · two-way desktop↔cloud sync · wholesale pricing · WhatsApp invoicing · owner-visibility tools. |


### Why shopkeepers choose it
1. **Never stops selling** — full offline mode; sells even when internet or database is down.
2. **No udhaar forgotten** — customer credit tracked automatically; pay-due at checkout; WhatsApp reminders.
3. **Thok + retail in one** — automatic wholesale pricing by customer type or quantity break.
4. **Works your way** — desktop app with a local database *or* the cloud web app, kept in sync.
5. **Owner in control from anywhere** — daily alerts, 0–100 shop-audit score, activity log.
6. **Free invoicing on WhatsApp** — branded invoice links, no paid API.



| Tier | Meaning | Use in a demo / proposal |
|------|---------|--------------------------|
| **P1 — Core** | What every shop uses daily. | Show first, always. |
| **P2 — Differentiators** | What sets Techsols POS apart. | Show to win the deal. |
| **P3 — Growth & modules** | Depth for bigger / specialised shops. | Show if the client needs it. |
| **P4 — Platform, admin & trust** | Control and security. | Mention for confidence; rarely demoed. |

---

## 1. P1 — Core (daily essentials — lead with these)

### 1.1 Point of Sale (selling)
- **Quick Sale** — fast single-screen checkout: scan/search, set qty, take payment.
- **Full POS screen** — register-style grid with cart, customer, and payment panels.
- **Keyboard shortcuts** — configurable hotkeys for every action (add item, pay, note, new customer…).
- **Multiple payment methods** — cash, card, QR in one sale.
- **Line discounts** — per-line %, with an optional "keep stock".
- **Draft / park sale** — save a cart and finish it later.
- **Invoice paper settings** — print A4, 80mm, or 58mm thermal with adjustable font size.

### 1.2 Customer credit (udhaar)
- **Credit sale / udhaar** — short or zero payment becomes a tracked customer due.
- **Customer dues / credit history** — outstanding balance per customer.
- **Pay due at checkout** — clear old pending bills right from Quick Sale.
- **Oldest-first allocation** — one payment spreads across unpaid bills automatically.

### 1.3 Products & inventory
- **Products** — full catalogue: code, price, cost, image, category, brand, unit.
- **Categories, Brands, Units** — organise the catalogue; base + sub units.
- **Quick "Add Stock"** — top up stock in one click.
- **Low-stock & slow-moving alerts** — what to restock or clear out.
- **Stock adjustments** — increase/decrease with a reason (damage, correction).

### 1.4 Customers
- **Customer directory** — type (retail / wholesale), contact, code.

### 1.5 Reports & dashboard
- **Dashboard** — sales, dues, stats and charts (timezone-correct, Asia/Karachi).
- **Standard reports** — sales, purchases, profit/loss, stock, customers, suppliers.
- **Daily Alerts panel** — reorder, dues, big discounts, slow stock at a glance.

---

## 2. P2 — Differentiators (what wins the deal)

### 2.1 Offline mode (works without internet)
- **Offline-first POS** — keeps selling with MySQL / network down.
- **Idempotent sales** — duplicate-proof on retry (`client_uuid`).
- **Offline spool + replay** — queued operations replay automatically on reconnect.
- **Offline PIN unlock** — unlock a cached session offline, no server round-trip.
- **No data loss on lock/logout** — unsynced sales are never wiped.
- **False-offline protection** — needs 2 failed pings before showing "Offline".
- **Broad coverage** — 17-entity replay registry (sales, products, clients, and more).

### 2.2 Desktop app & two-way sync
- **Per-site desktop installer** — one `.exe` per shop with a bundled local database.
- **Cloud ↔ local two-way sync** — sales, purchases, returns, transfers, payments, products, stock flow both ways.
- **Two-way stock sync** — stock deltas and "set stock to N" propagate both directions.
- **Chronological replay** — operations replay in order so stock lands before the sale.
- **OTA code updater** — signed over-the-air updates pushed to shops.

### 2.3 Wholesale (thok) pricing
- **Wholesale rate** — auto price for wholesale customers *or* when line qty ≥ wholesale qty.
- **Wholesale on quotations** — "Sell at Wholesale Rate" toggle on quote lines.

### 2.4 WhatsApp & QR
- **Send invoice via WhatsApp** — free `wa.me` link with a branded invoice-PDF link (no paid API).
- **Pay-by-QR (manual)** — show a QR of the shop's Easypaisa/JazzCash/bank/Raast number + amount; cashier confirms receipt.

### 2.5 Owner visibility & control
- **Shop Audit** — periodic 0–100 health score from dues, payables, discounts, stock, cash, staff.
- **Stock Card (in/out ledger)** — per-product opening + every movement with running balance.
- **Activity log** — audit trail of user actions.
- **Cash register** — open/close sessions and reconcile cash.

### 2.6 Quick-sale conveniences
- **Inline "+ New Customer"** (Alt+N) — add and select a customer without leaving the sale.
- **Variable units** — sell by weight / volume, not just whole pieces.

---

## 3. P3 — Growth & Add-on Modules (depth for bigger / specialised shops)

| Group | Features |
|-------|----------|
| **Sales management** | Sales list (searchable, mobile-responsive) · create/edit/delete · sale returns · download branded PDF · **recycle bin** (restore with stock + payment) |
| **Quotations** | Create/edit · convert approved quote → sale in one click |
| **Purchases & suppliers** | Purchases · purchase returns · credit purchases (payables) · providers · **reorder suggestions** (+ draft PO) · **recycle bin** |
| **Inventory depth** | Variants (size/colour) · combined/bundle products · multiple warehouses · transfers · stock count/physical audit · **recycle bin** (keeps image) |
| **Payments & cash** | Card (Stripe) · deposits & expenses · transfer between accounts · chart of accounts |
| **Extra modules** | **HRM** (employees, attendance, leave, shifts, payroll) · **Projects & Tasks** · **Online Store** · **Shipments** · notifications & templates · credit-proof attachments (auto-purged 30 days) |

---

## 4. P4 — Platform, Admin & Trust (confidence; rarely demoed)

| Group | Features |
|-------|----------|
| **Users, roles & access** | Users management · roles & group permissions (e.g. Cashier) · **per-user access control** · **owner feature-access toggles** · friendly "not authorised" redirects |
| **Multi-tenant SaaS** | Many shops, each fully isolated · per-shop subdomains / custom domains + SSL · super-admin provisioning · feature gating · support impersonation with audit log · per-tenant branding & currency |
| **Settings** | POS · general/store · currency · SMS (Infobip/Nexmo) · email/SMTP + templates · payment gateway (Stripe) · backups · in-app code update + migrations |
| **Security & reliability** | Row-level isolation per shop · server-authoritative totals/stock/invoice numbers · per-device license keys (dormant) · desktop DB password · installer secrets hardening · expiring sync tokens · backup-first site tooling |

---

## 5. How It Works — a Sale, End to End

```mermaid
flowchart LR
    A["Cashier opens<br/>Quick Sale"] --> B{Online?}
    B -- "Yes" --> C["Server validates<br/>+ checks stock"]
    B -- "No (offline)" --> D["Save to device queue<br/>real invoice no. assigned"]
    C --> E["Record sale, payment,<br/>decrement stock"]
    D --> F["Auto-sync on reconnect<br/>(duplicate-proof)"]
    F --> E
    E --> G["Dashboard, reports &<br/>customer dues updated"]
    G --> H["Invoice: print / PDF /<br/>WhatsApp link"]

    style B fill:#fff3cd,stroke:#d39e00
    style D fill:#e8f5e9,stroke:#2e7d32
    style E fill:#e3f2fd,stroke:#1565c0
```

**Key promise:** the shop keeps selling in both paths, and sales are never duplicated and never lost —
invoice numbers, totals, and stock are always confirmed by the server.

---

## 6. Delivery Models — One Product, Three Ways

```mermaid
flowchart TB
    subgraph Cloud["☁️ Cloud (SaaS)"]
      W["Web app<br/>yourshop.techsolsint.com"]
    end
    subgraph Shop["🏪 In the Shop"]
      P["Offline PWA<br/>(browser)"]
      X["Desktop App<br/>(.exe + local DB)"]
    end

    W <-->|"two-way sync"| X
    P -->|"queue & replay"| W

    style Cloud fill:#e3f2fd,stroke:#1565c0
    style Shop fill:#e8f5e9,stroke:#2e7d32
```

- **Cloud SaaS** — nothing to install; access from anywhere; each shop gets its own branded subdomain.
- **Offline PWA** — install from the browser; keeps selling with no internet.
- **Desktop App** — a dedicated `.exe` per shop with a local database that **syncs both ways** with the cloud.

---

## 7. Feature Snapshot (for proposals)

| Area | Highlights | Tier |
|------|-----------|------|
| Point of Sale | Quick Sale, Full POS, shortcuts, drafts, paper sizes | **P1** |
| Customer credit (udhaar) | Dues, pay-at-checkout, oldest-first allocation | **P1** |
| Inventory | Catalogue, add-stock, alerts, adjustments | **P1** |
| Reports & dashboard | Dashboard, P&L, daily alerts | **P1** |
| Offline mode | Sells offline, auto-sync, PIN unlock, no data loss | **P2** |
| Desktop + two-way sync | Per-shop `.exe`, cloud↔local, OTA updates | **P2** |
| Wholesale (thok) | Auto rate by customer/qty | **P2** |
| WhatsApp / QR pay | Free invoice links, manual QR pay | **P2** |
| Owner visibility | Shop-audit score, stock card, activity log, cash register | **P2** |
| Sales / Quotations / Purchases | Full lifecycle, returns, recycle bins, reorder | P3 |
| Inventory depth | Variants, combos, warehouses, transfers, stock count | P3 |
| Payments & cash | Stripe, deposits/expenses, transfers, accounts | P3 |
| Extra modules | HRM, Projects, Online Store, Shipments | P3 |
| Users & access | Roles, per-user access, owner toggles | P4 |
| Platform & security | Multi-tenant, domains, isolation, licensing | P4 |

---

## 8. Suggested Packaging (optional — mirrors how the market sells POS)

```mermaid
flowchart LR
    S["<b>Starter</b><br/>Single shop<br/>P1 core"] --> G["<b>Growth</b><br/>+ Offline + Wholesale<br/>+ WhatsApp"] --> B["<b>Business</b><br/>+ Desktop sync<br/>+ Multi-warehouse"] --> Pro["<b>Pro</b><br/>+ HRM + Online Store<br/>+ Multi-branch"]
    style S fill:#eceff1,stroke:#607d8b
    style G fill:#c8e6c9,stroke:#2e7d32
    style B fill:#bbdefb,stroke:#1565c0
    style Pro fill:#ffe0b2,stroke:#e65100
```

*Illustrative plan ladder: each tier adds the next band of features from Sections 3–6.*

---

## 9. Next Steps

1. **One-page sell sheet** — distil Sections 1, 3 and 4 (the P1 + P2 story).
2. **Pricing/plan table** — finalise the ladder in Section 10 with prices.
3. **Industry one-pagers** — kiryana, mobile shop, wholesaler; same features, industry wording.
4. **3-minute demo** — follow the P1 → P2 order; use the diagrams in Sections 7–8.
5. **Single-page website** — a public landing page is included alongside this plan
   (`mockups/techsols-pos-landing.html`) built from these same sections.

> *P1/P2 is the demo script. P3/P4 are the "yes, it also does that" answers.*
