// Offline warm-up — proactively cache EVERYTHING the POS screens read, on every online
// boot and on each reconnect. Without this, the per-screen caches ("pos_data",
// "pos_products_<wid>", purchase reference data + product lists) only fill when a screen
// is actually opened online — so reloading after XAMPP/MySQL goes down would leave Quick
// Sale and Create Purchase with empty dropdowns. Warming here makes the local IndexedDB
// store the complete source of truth the moment the DB disappears.
//
// Every call reuses the EXACT same endpoints + URL params the screens use online, and
// writes the SAME cache keys they read offline — so there is no data-shape drift and no
// change to the online code paths. All failures are swallowed: warm-up must never break
// app boot, and a partial warm-up (e.g. one warehouse 500s) still caches the rest.

import db from "./offlineDb";
import serverSpool from "./serverSpool";

// Run an array of warehouse ids through `fn` one at a time (sequential, so we never fire
// a burst of N heavy product queries at once on a single-threaded dev server).
function forEachWarehouse(warehouses, fn) {
  return (warehouses || []).reduce(
    (p, w) => p.then(() => fn(w && w.id).catch(() => {})),
    Promise.resolve()
  );
}

// --- SALES (Quick Sale) ---------------------------------------------------------------
function cacheSaleRefData() {
  // clients, accounts, warehouses, defaults — keyed "pos_data" (quick_sale GetElementsPos).
  return window.axios.get("pos/data_create_pos").then((res) => {
    return db.put("refdata", { key: "pos_data", data: res.data }).then(() => res.data);
  });
}
function cacheSaleProducts(wid) {
  if (!wid) return Promise.resolve();
  // Same URL + params quick_sale.loadProducts uses → identical shape, keyed per warehouse.
  return window.axios
    .get("get_Products_by_warehouse/" + wid + "?all_stock=1&is_sale=1&product_service=1&product_combo=1")
    .then((res) => db.put("refdata", { key: "pos_products_" + wid, data: res.data }));
}

// --- PURCHASES (Create Purchase) ------------------------------------------------------
function cachePurchaseRefData() {
  // suppliers + warehouses + defaultWarehouse — keyed "purchase_refdata" (GetElements).
  return window.axios.get("purchases/create").then((res) => {
    return db.put("refdata", { key: "purchase_refdata", data: res.data }).then(() => res.data);
  });
}
function cachePurchaseProducts(wid) {
  if (!wid) return Promise.resolve();
  // Same URL + params create_purchase.Get_Products_By_Warehouse uses, keyed per warehouse.
  return window.axios
    .get("get_Products_by_warehouse/" + wid + "?stock=0&product_service=0")
    .then((res) => db.put("refdata", { key: "purchase_products_" + wid, data: res.data }));
}

// --- SALE RETURNS -----------------------------------------------------------------------
// Cache the RECENT sales + each one's return-create form, so a Sale Return can be created
// offline against a recent sale (the common case) without having opened it online first.
// Bounded (RECENT_RETURNS) and sequential to avoid a request burst on the dev server.
const RECENT_RETURNS = 20;
function cacheRecentSaleReturns() {
  // Same list endpoint the Sales index uses; newest first. Shape: { sales: [...] }.
  return window.axios
    .get(
      "sales?page=1&Ref=&date=&client_id=&statut=&customer_phone=&warehouse_id=" +
        "&payment_statut=&shipping_status=&SortField=id&SortType=desc&search=&limit=" + RECENT_RETURNS
    )
    .then((res) => {
      const sales = (res.data && (res.data.sales || res.data.data)) || [];
      // Cache the list itself (so the offline user can pick a sale to return), then each form.
      return db.put("refdata", { key: "sales_recent", data: sales }).then(() =>
        (sales || []).slice(0, RECENT_RETURNS).reduce(
          (p, s) =>
            p.then(() =>
              window.axios
                .get("returns/sale/create_sell_return/" + s.id)
                .then((r) => db.put("refdata", { key: "sale_return_form_" + s.id, data: r.data }))
                .catch(() => {})
            ),
          Promise.resolve()
        )
      );
    });
}

// --- SALE INVOICES ----------------------------------------------------------------------
// Pre-cache each recent sale's INVOICE payload (sales_print_invoice/{id}) so the "Invoice"
// action on the All Sales page renders OFFLINE without having opened that sale online first.
// The axios interceptor (isInvoiceUrl in main.js) caches every fetched invoice automatically
// under "invoice:<url>", so we just request them. Reuses the recent-sales list cached by
// cacheRecentSaleReturns (runs before this in the chain); bounded + sequential + best-effort.
function cacheRecentInvoices() {
  return db.get("refdata", "sales_recent")
    .then((row) => {
      const sales = (row && row.data) || [];
      return sales.slice(0, RECENT_RETURNS).reduce(
        (p, s) => p.then(() => (s && s.id ? window.axios.get("sales_print_invoice/" + s.id).catch(() => {}) : null)),
        Promise.resolve()
      );
    })
    .catch(() => {});
}

// --- PURCHASE RETURNS -------------------------------------------------------------------
// Same idea as sale returns: cache recent purchases + each one's return form.
function cacheRecentPurchaseReturns() {
  return window.axios
    .get(
      "purchases?page=1&Ref=&date=&supplier_id=&statut=&warehouse_id=" +
        "&payment_statut=&SortField=id&SortType=desc&search=&limit=" + RECENT_RETURNS
    )
    .then((res) => {
      const purchases = (res.data && (res.data.purchases || res.data.data)) || [];
      return db.put("refdata", { key: "purchases_recent", data: purchases }).then(() =>
        (purchases || []).slice(0, RECENT_RETURNS).reduce(
          (p, pu) =>
            p.then(() =>
              window.axios
                .get("returns/purchase/create_purchase_return/" + pu.id)
                .then((r) => db.put("refdata", { key: "purchase_return_form_" + pu.id, data: r.data }))
                .catch(() => {})
            ),
          Promise.resolve()
        )
      );
    });
}

// --- QUOTATIONS -------------------------------------------------------------------------
// Cache the quotation create form (clients/warehouses + quotation_with_stock) and each
// warehouse's product list with the SAME params the screen uses.
function cacheQuotationForms() {
  return window.axios
    .get("quotations/create")
    .then((res) => {
      const d = res.data || {};
      return db.put("refdata", { key: "quotation_create", data: d }).then(() => {
        const stock = d.quotation_with_stock;
        const whs = d.warehouses || [];
        return forEachWarehouse(whs, (wid) => {
          if (!wid) return Promise.resolve();
          return window.axios
            .get("get_Products_by_warehouse/" + wid + "?stock=" + stock + "&product_service=1&product_combo=1")
            .then((r) => db.put("refdata", { key: "quotation_products_" + wid, data: r.data }));
        });
      });
    })
    .catch(() => {});
}

// --- ADJUSTMENTS / TRANSFERS ------------------------------------------------------------
// Both load a create form (warehouses) + per-warehouse products with their own params.
function cacheFormWithProducts(createUrl, formKey, productParams, productKeyPrefix) {
  return window.axios
    .get(createUrl)
    .then((res) => {
      const d = res.data || {};
      return db.put("refdata", { key: formKey, data: d }).then(() =>
        forEachWarehouse(d.warehouses || [], (wid) => {
          if (!wid) return Promise.resolve();
          return window.axios
            .get("get_Products_by_warehouse/" + wid + productParams)
            .then((r) => db.put("refdata", { key: productKeyPrefix + wid, data: r.data }));
        })
      );
    })
    .catch(() => {});
}
function cacheAdjustmentTransferForms() {
  return cacheFormWithProducts(
    "adjustments/create", "adjustment_create",
    "?stock=0&product_service=0&product_combo=1", "adjustment_products_"
  ).then(() =>
    cacheFormWithProducts(
      "transfers/create", "transfer_create",
      "?stock=1&product_service=0&product_combo=1", "transfer_products_"
    )
  );
}

// --- SIMPLE STATIC FORMS (expense / deposit) --------------------------------------------
// These create screens only need reference data (categories, warehouses, accounts), so one
// cached response makes the whole screen work offline.
function cacheSimpleForms() {
  return window.axios
    .get("expenses/create")
    .then((res) => db.put("refdata", { key: "expense_create", data: res.data }))
    .catch(() => {})
    .then(() => window.axios.get("deposits/create"))
    .then((res) => db.put("refdata", { key: "deposit_create", data: res.data }))
    .catch(() => {});
}

// --- FULL DATA SNAPSHOT -----------------------------------------------------------------
// One consolidated JSON store of the WHOLE tenant's operational data (master data in full +
// recent transactions with their line items), tenant-scoped server-side. Stored under a
// single "full_snapshot" key so any screen/report can read the entire dataset offline from
// one place ("as of last online"). limit=0 → the server returns the COMPLETE history (no cap)
// so the whole site works offline, not just the most recent transactions.
function cacheFullSnapshot() {
  return window.axios
    .get("offline/full_snapshot?limit=0")
    .then((res) =>
      db.put("refdata", {
        key: "full_snapshot",
        data: res.data,
        saved_at: Date.now(),
      })
    )
    .catch(() => {});
}

// --- MAIN REPORTS -----------------------------------------------------------------------
// Pre-fetch EVERY report page's default view so all reports are available offline without
// opening each one first. The axios response interceptor caches every matched report GET
// (isReportUrl) automatically, so simply requesting them here populates the offline cache.
// Offline reads fall back by base URL (query stripped), so the default view mirrors offline
// even if the user later tweaks a filter/page. Sequential + best-effort.
// IMPORTANT: each URL must use the SAME leading-slash form the matching report page uses,
// so the offline base-prefix match ("report:" + url.split("?")[0]) lines up.
function cacheMainReports() {
  const urls = [
    // --- already-warmed core six -------------------------------------------------------
    "/report/sales?page=1&SortField=date&SortType=desc&search=&limit=25&from=&to=&warehouse_id=",
    "/report/purchases?page=1&SortField=date&SortType=desc&search=&limit=25&from=&to=&warehouse_id=",
    "report/stock?page=1&SortField=id&SortType=desc&search=&limit=25&warehouse_id=",
    // NOTE: Profit & Loss is warmed by cacheProfitAndLoss() (with a REAL date range), not here.
    // The empty-date URL returns 0.00 for P&L and pollutes the offline fallback, so it's omitted.
    "report/top_products?page=1&limit=25&from=&to=&warehouse_id=",
    "report/inventory_valuation_summary?page=1&limit=25&warehouse_id=",
    // --- customers & suppliers ---------------------------------------------------------
    "report/client?page=1&SortField=id&SortType=desc&search=&limit=25&from=&to=&warehouse_id=",
    "report/provider?page=1&SortField=id&SortType=desc&search=&limit=25&from=&to=&warehouse_id=",
    "report/top_customers?page=1&limit=25&from=&to=&warehouse_id=",
    // --- product-centric reports -------------------------------------------------------
    "report/product_report?page=1&SortField=id&SortType=desc&search=&limit=25&warehouse_id=",
    "report/product_sales_report?page=1&SortField=id&SortType=desc&search=&limit=25&from=&to=&warehouse_id=",
    "report/product_purchases_report?page=1&SortField=id&SortType=desc&search=&limit=25&from=&to=&warehouse_id=",
    // --- money reports -----------------------------------------------------------------
    "report/deposits_report?page=1&SortField=id&SortType=desc&search=&limit=25&from=&to=&warehouse_id=",
    "report/expenses_report?page=1&SortField=id&SortType=desc&search=&limit=25&from=&to=&warehouse_id=",
    // --- users -------------------------------------------------------------------------
    "report/users?page=1&SortField=id&SortType=desc&search=&limit=25&from=&to=&warehouse_id=",
    // --- quantity / stock alerts (NOT a report/* url — kept in sync with isReportUrl) --
    "get_products_stock_alerts?page=1&warehouse=&limit=25",
    // --- warehouse report (page fires several calls on mount; warm each base) ----------
    "report/warehouse_report?warehouse_id=",
    "report/sales_warehouse?page=1&SortField=id&SortType=desc&search=&limit=25&warehouse_id=",
    "report/quotations_warehouse?page=1&SortField=id&SortType=desc&search=&limit=25&warehouse_id=",
    "report/returns_sale_warehouse?page=1&SortField=id&SortType=desc&search=&limit=25&warehouse_id=",
    "report/returns_purchase_warehouse?page=1&SortField=id&SortType=desc&search=&limit=25&warehouse_id=",
    "report/expenses_warehouse?page=1&SortField=id&SortType=desc&search=&limit=25&warehouse_id=",
  ];
  return urls.reduce(
    (p, u) => p.then(() => window.axios.get(u).catch(() => {})),
    Promise.resolve()
  );
}

// --- PROFIT & LOSS (fixed-key report) ---------------------------------------------------
// The Profit & Loss page does NOT read the generic report interceptor cache — it reads its
// OWN fixed key "report_profit_and_loss" (profit_and_loss.vue applyCache). So warming it via
// cacheMainReports is not enough: without this, offline P&L shows all 0.00 until the user
// opens the report online once. Here we fetch the SAME default view the page shows (all
// warehouses, all time) and write the EXACT key the page reads, so offline P&L always shows
// real, fresh figures after any online boot.
function cacheProfitAndLoss() {
  var startDate = new Date("01/01/2000").toISOString();
  var endDate = new Date().toISOString();
  return window.axios
    .get("report/profit_and_loss?to=" + endDate + "&from=" + startDate + "&warehouse_id=")
    .then((res) => {
      if (res && res.data && res.data.data) {
        return Promise.all([
          // 1) The key the page's applyCache() reads directly.
          db.put("refdata", { key: "report_profit_and_loss", data: res.data }),
          // 2) The offline report fallback (main.js) returns the ALPHABETICALLY-FIRST
          //    "report:report/profit_and_loss..." entry — which is the empty-date URL
          //    ("?to=&from=&warehouse_id="), and the server returns 0.00 for P&L with no date
          //    range. So we overwrite THAT exact key with the real wide-date figures, so the
          //    offline fallback serves real numbers instead of zeros.
          db.put("refdata", { key: "report:report/profit_and_loss?to=&from=&warehouse_id=", data: res.data }),
        ]);
      }
    })
    .catch(() => {});
}

// --- MAIN LIST SCREENS ------------------------------------------------------------------
// Pre-fetch the main resource list endpoints so their management screens (Products, Clients,
// Suppliers, Categories, Units, Expenses, Deposits, Quotations, Adjustments, Transfers) show
// data offline without visiting each first. The axios interceptor caches every matched list
// GET automatically, so simply requesting them here populates the offline cache.
function cacheMainLists() {
  const q = "?page=1&SortField=id&SortType=desc&search=&limit=100";
  const urls = [
    "products" + q + "&warehouse_id=&category_id=&brand_id=",
    "clients" + q, "providers" + q, "categories" + q, "units" + q, "brands" + q,
    "expenses" + q, "deposits" + q, "quotations" + q, "adjustments" + q, "transfers" + q,
    // The full Sales/Purchases lists and the RETURN lists (their list pages request these).
    // isReportUrl matches all of them, so requesting here caches them for offline; the offline
    // base-prefix fallback then serves them even when the user later tweaks a filter/page.
    "sales" + q + "&Ref=&date=&client_id=&statut=&customer_phone=&warehouse_id=&payment_statut=&shipping_status=",
    "purchases" + q + "&Ref=&date=&supplier_id=&statut=&warehouse_id=&payment_statut=",
    "returns/sale" + q + "&Ref=&date=&sale_id=&client_id=&statut=&warehouse_id=&payment_statut=",
    "returns/purchase" + q + "&Ref=&date=&purchase_id=&provider_id=&statut=&warehouse_id=&payment_statut=",
  ];
  return urls.reduce(
    (p, u) => p.then(() => window.axios.get(u).catch(() => {})),
    Promise.resolve()
  );
}

// --- HRM + ACCOUNTING LISTS -------------------------------------------------------------
// Pre-fetch the HRM (employees, departments, designations, attendance, leaves, leave types,
// holidays, payrolls, office shifts, company) and Accounting (accounts, transfer money) list
// endpoints so those screens show data offline without opening each online first. Each is
// matched by isReportUrl (main.js), so requesting them here caches them; the offline
// base-prefix fallback serves them even when the user later tweaks a filter/page.
function cacheHrmAccountingLists() {
  const q = "?page=1&SortField=id&SortType=desc&search=&limit=100";
  const urls = [
    "employees" + q, "departments" + q, "designations" + q, "attendances" + q,
    "leave" + q, "leave_type" + q, "holiday" + q, "payroll" + q, "office_shift" + q,
    "company" + q,
    "accounts" + q, "transfer_money" + q,
  ];
  return urls.reduce(
    (p, u) => p.then(() => window.axios.get(u).catch(() => {})),
    Promise.resolve()
  );
}

let _running = false;
export function warmup() {
  // Runs in the BACKGROUND after the page renders (via onlineTasks), so it never blocks the
  // load. It caches all the offline data — so it must run on every online boot to keep the
  // offline cache populated & fresh. The _running guard just prevents overlapping runs.
  if (_running) return Promise.resolve();
  _running = true;
  var saleWarehouses = [];

  // Each step is ISOLATED: a failure in one (e.g. pos/data_create_pos 500s) must NOT skip the
  // rest — that was the "can't see ANY data offline" bug (one early rejection propagated
  // through every .then and cached nothing). Steps run in order (CRITICAL/cheap first: POS
  // data, all lists, reports; HEAVY per-record caching last), but every step is caught.
  var steps = [
    () => cacheSaleRefData().then((d) => {
      saleWarehouses = (d && d.warehouses) || [];
      return forEachWarehouse(saleWarehouses, cacheSaleProducts);
    }),
    () => serverSpool.refreshTicket(),
    () => cacheFullSnapshot(),
    () => cacheMainLists(),
    () => cacheHrmAccountingLists(),
    () => cacheMainReports(),
    () => cacheProfitAndLoss(),
    () => cachePurchaseRefData().then((pd) => forEachWarehouse((pd && pd.warehouses) || saleWarehouses, cachePurchaseProducts)),
    () => cacheSimpleForms(),
    () => cacheQuotationForms(),
    () => cacheAdjustmentTransferForms(),
    () => cacheRecentSaleReturns(),
    () => cacheRecentInvoices(),
    () => cacheRecentPurchaseReturns(),
  ];

  return steps
    .reduce((p, step) => p.then(() => Promise.resolve().then(step).catch(() => {})), Promise.resolve())
    .then(() => { _running = false; });
}
