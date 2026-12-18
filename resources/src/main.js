import store from "./store";

import Vue from "vue";
import router from "./router";
import App from "./App.vue";
import Auth from './auth/index.js';
window.auth = new Auth();

// Offline mode (Phases 2, 4 & 5): imports only here. The executable init MUST run
// after window.axios is configured further down, so it lives in initOffline() below.
import * as connectivity from "./offline/connectivity";
import * as syncEngine from "./offline/syncEngine";
import * as opSyncEngine from "./offline/opSyncEngine";
import * as purchaseOffline from "./offline/purchaseOffline";
import * as numberPool from "./offline/numberPool";
import pinLock from "./offline/pinLock";
import * as warmup from "./offline/warmup";
import { refreshBootstrap } from "./offline/refCache";
import offlineDbMain from "./offline/offlineDb";
// Shared cross-tenant cache-key list + identity helper (single source of truth with the
// wipe logic in the auth store module) — used by the boot guard below.
import { TENANT_CACHE_KEY_RE, identityOf } from "./store/modules/auth";
import { ValidationObserver, ValidationProvider, extend, localize } from 'vee-validate';
import * as rules from "vee-validate/dist/rules";

localize({
  en: {
    messages: {
      required: 'This field is required',
      required_if: 'This field is required',
      regex: 'This field must be a valid',
      mimes: `This field must have a valid file type.`,
      size: (_, { size }) => `This field size must be less than ${size}KB.`,
      min: 'This field must have no less than {length} characters',
      max: (_, { length }) => `This field must have no more than ${length} characters`
    }
  },
});
// Install VeeValidate rules and localization
Object.keys(rules).forEach(rule => {
  extend(rule, rules[rule]);
});

// Register it globally
Vue.component("ValidationObserver", ValidationObserver);
Vue.component('ValidationProvider', ValidationProvider);


// QR code GENERATOR (Pay-by-QR + future receipt QR). qrcode.vue@1 is Vue-2 compatible and
// renders fully offline (no network), so a QR shows even when the shop is offline.
import QrcodeVue from 'qrcode.vue';
Vue.component('qrcode-vue', QrcodeVue);

// Per-company FEATURE GATE helper, usable in any component/template as $featureOn('key').
// Reads the logged-in company's enabled feature set (user.enabled_features, from get_user_auth).
// Fails OPEN: if the set isn't loaded yet (null), everything is allowed — so gating can never
// wrongly hide a feature before the user context arrives. Used to gate inline POS behaviours
// (Pay-by-QR, wholesale, WhatsApp invoice, payment-proof, credit) that aren't menu routes.
Vue.prototype.$featureOn = function (key) {
  try {
    var f = store.getters.enabledFeatures;
    return !f || f.indexOf(key) !== -1;
  } catch (e) {
    return true;
  }
};

Vue.component('qrcode-scanner', {
  props: {
    qrbox: {
      type: Number,
      default: 250
    },
    fps: {
      type: Number,
      default: 10
    },
  },
  data() {
    return {
      isFirstScan: true,
      html5QrcodeScanner: null,
    };
  },
  template: `<div id="reader"></div>`, // Use ref instead of id for dynamic rendering

  mounted () {
    this.initializeScanner();
  },
  methods: {
    initializeScanner() {
      const config = {
        fps: this.fps,
        qrbox: this.qrbox,
      };
      this.html5QrcodeScanner = new Html5QrcodeScanner('reader', config); // Use id for dynamic rendering
      this.html5QrcodeScanner.render(this.onScanSuccess);
    },
    onScanSuccess (decodedText, decodedResult) {
      if (this.isFirstScan) {
        this.isFirstScan = false;
        this.$emit('result', decodedText, decodedResult);
      } else {
        this.html5QrcodeScanner.stop();
      }
    },

  },

  beforeDestroy() {
    if (this.html5QrcodeScanner) {
      this.html5QrcodeScanner.clear();
    }
  }

});

import StockyKit from "./plugins/stocky.kit";
Vue.use(StockyKit);
import VueCookies from 'vue-cookies'
Vue.use(VueCookies);

var VueCookie = require('vue-cookie');
Vue.use(VueCookie);

// Lazy-load vue-excel-xlsx: its component pulls in SheetJS/xlsx (~900KB), but Excel export is only
// used on a handful of list pages. Registering it as an ASYNC global component (instead of the eager
// Vue.use plugin) splits xlsx into its own chunk that downloads ONLY when a <vue-excel-xlsx> button
// is actually rendered — taking ~900KB out of the always-loaded main bundle. Same component name, so
// every page's <vue-excel-xlsx> usage keeps working unchanged.
Vue.component("vue-excel-xlsx", () =>
    import(/* webpackChunkName: "vue-excel-xlsx" */ "vue-excel-xlsx/VueExcelXlsx.vue")
);

window.axios = require('axios');
window.axios.defaults.baseURL = '/api/';

window.axios.defaults.withCredentials = true;
window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

// Offline mode init — runs AFTER window.axios is configured above (otherwise the
// boot-time drain/bootstrap would hit an undefined window.axios and crash the app).
(function initOffline() {
  // SECURITY (cross-tenant): run SYNCHRONOUSLY at boot, BEFORE Vue mounts or any screen can
  // read the offline cache, so a previous tenant's cached reads/snapshots can never leak to
  // the next user of this shared browser. Wipe when EITHER:
  //   (a) there is no cached session (logged out / first visit), OR
  //   (b) the cached session's identity disagrees with elite_cache_identity (a foreign/stale
  //       state — closes the offline cold-boot race where a mismatched session could paint
  //       the previous tenant's data before the async .catch wipe in auth.js lands).
  // Uses the SAME key list (TENANT_CACHE_KEY_RE) and identity helper as auth.js.
  try {
    var authRaw = localStorage.getItem("elite_auth_cache");
    var needWipe = false;
    if (!authRaw) {
      needWipe = true;
    } else {
      var au = null;
      try { au = JSON.parse(authRaw); } catch (e) { au = null; }
      if (au && au.enc) {
        // Phase 4: the cache is ENCRYPTED (a PIN is enrolled). We can't read the user without the
        // PIN — but that's fine: it can't leak (it's encrypted), the readable refdata store is
        // already per-identity namespaced, and the identity-change wipe still runs in auth.js's
        // online get_user_auth path. So DO NOT wipe here (doing so would nuke the PIN + queues).
        needWipe = false;
      } else {
        var cachedUser = au && au.user ? au.user : null;
        if (!cachedUser) {
          needWipe = true;
        } else {
          var storedIdentity = localStorage.getItem("elite_cache_identity");
          if (storedIdentity && identityOf(cachedUser) !== storedIdentity) needWipe = true;
        }
      }
    }
    if (needWipe) {
      Object.keys(localStorage).forEach(function (k) {
        if (TENANT_CACHE_KEY_RE.test(k)) localStorage.removeItem(k);
      });
      offlineDbMain.wipeAll().catch(function () {});
    }
  } catch (e) { /* storage disabled — skip */ }

  syncEngine.bindStore(store);
  opSyncEngine.bindStore(store);   // generic offline transactions (returns, quotations, ...)

  // Cache the module config so the static offline shell (public/offline.html) can boot
  // the SPA with the real modules when the server is down.
  try { if (window.config) localStorage.setItem("elite_config", JSON.stringify(window.config)); } catch (e) {}

  // The service worker's install handler already precaches the whole app (see public/sw.js).
  // Do only a LIGHT TOP-UP here for the rare case its precache didn't finish (e.g. the user
  // went offline mid-install): if the SW cache is already substantially complete we do NOTHING.
  // (Re-fetching all ~155 assets on every refresh saturated the server and made refreshes slow
  // — this is the fix for that.) We discover the SW cache by its build-hash name at runtime.
  if ("caches" in window && navigator.onLine) {
    caches.keys().then(function (keys) {
      var name = keys.filter(function (k) { return k.indexOf("elitepos-shell-") === 0; }).sort().pop();
      if (!name) return; // SW hasn't created its cache yet — its own install precache covers this load
      return caches.open(name).then(function (c) {
        return c.keys().then(function (cached) {
          // Build the set of already-cached paths, then cache ONLY the manifest assets that
          // are missing. This GUARANTEES every route chunk ends up cached after an online boot
          // (so no page is "stuck" offline), while costing ZERO chunk fetches when already
          // complete — it just reuses the browser HTTP cache for any gaps. This is the fix for
          // "some pages stuck offline": the SW precache may not finish, this fills the rest.
          var have = {};
          cached.forEach(function (r) { try { have[new URL(r.url).pathname] = 1; } catch (e) {} });
          return fetch("/precache-manifest.json", { cache: "no-store" })
            .then(function (r) { return r.json(); })
            .then(function (list) {
              var missing = (list || []).filter(function (u) { return !have[u]; });
              missing.forEach(function (u) { c.add(u).catch(function () {}); });
            });
        });
      });
    }).catch(function () {});
  }

  // The moment we have real internet: upload queued sales and refresh the cached
  // catalog (also resets the 90-hour window). Errors are ignored (e.g. not logged in).
  function onlineTasks() {
    try {
      syncEngine.drainOutbox();
      purchaseOffline.drainPurchaseOutbox();   // upload queued offline purchases too
      opSyncEngine.drainOps();                 // upload queued offline returns/quotations/etc.
      numberPool.refillIfLow();                // top the invoice-number pool back up to 500
      refreshBootstrap().then(() => store.dispatch("offline/refreshMeta")).catch(function () {});
      warmup.warmup();                         // pre-cache all POS reads so the WHOLE POS works offline
    } catch (e) { /* never let offline init break app boot */ }
  }

  connectivity.onChange(function (online) {
    store.dispatch("offline/setOnline", online);
    if (online) onlineTasks();
  });
  connectivity.start();
  store.dispatch("offline/setOnline", connectivity.isOnline());
  store.dispatch("offline/refreshMeta");
  store.dispatch("offline/refreshPending");
  if (connectivity.isOnline()) onlineTasks();

  // Offline PIN-unlock (Phase 3): on a COLD OFFLINE boot with a PIN enrolled, lock immediately so
  // the unlock screen shows without a flash of app content. (The auth store's offline hydrate path
  // is the authoritative gate; this just avoids a render race.)
  try {
    if (!connectivity.isOnline() && pinLock.pinEnrolledSync()) {
      store.commit("offline/SET_LOCKED", true);
    }
  } catch (e) { /* never let this block boot */ }

  // Service worker: on real hosts, register it so the shell opens offline after one visit.
  // On localhost (local development) DO NOT register it — and actively unregister any SW left
  // over from a previous build + clear its caches — so local edits always serve fresh with a
  // plain refresh (no stale cache, no hard-reload, no manual rebuild of the cache list).
  var __isLocalDev = /^(localhost|127\.0\.0\.1|\[::1\])$/.test(location.hostname);
  if ("serviceWorker" in navigator) {
    if (__isLocalDev) {
      navigator.serviceWorker.getRegistrations()
        .then(function (regs) { regs.forEach(function (r) { r.unregister(); }); })
        .catch(function () {});
      if (window.caches && caches.keys) {
        caches.keys().then(function (keys) { keys.forEach(function (k) { caches.delete(k); }); }).catch(function () {});
      }
    } else {
      window.addEventListener("load", function () {
        navigator.serviceWorker.register("/sw.js").catch(function () {});
      });
    }
  }

  // PWA install capture — used by the super-admin "Install now on this device" button
  // (Sites → Download). The browser fires beforeinstallprompt only when the app is
  // installable and not yet installed; we stash it so the UI can trigger it on demand.
  window.addEventListener("beforeinstallprompt", function (e) {
    e.preventDefault();
    window.__deferredInstallPrompt = e;
    window.dispatchEvent(new CustomEvent("pwa-installable"));
  });
  window.addEventListener("appinstalled", function () {
    window.__deferredInstallPrompt = null;
    window.dispatchEvent(new CustomEvent("pwa-installed"));
  });

})();

// OFFLINE FAIL-FAST (request): once we KNOW the DB/server is unreachable, don't even try
// to send GET reads — they would reach `artisan serve` and hang ~10s on the dead MySQL
// before failing. Reject instantly so each screen falls back to its IndexedDB cache, so
// "XAMPP off" feels the same as "network off". Writes pass through untouched (sales &
// purchases do their own offline queueing in-component). The heartbeat /api/ping uses a
// RAW fetch (not axios), so it is never short-circuited and can still flip us back online.
// Report URLs (e.g. /report/sales?...) are cached while online and mirrored offline, so all
// report pages work offline with no per-page changes.
// Read endpoints whose responses are cached online and mirrored offline: all reports PLUS
// the main resource LIST endpoints (so every list screen renders offline, not just the POS).
// Only the "?..."-style list URLs match (e.g. "products?page=1"), never a detail like
// "products/5", and never the POS's own get_Products_by_warehouse (which has its own cache).
function isReportUrl(u) {
  if (typeof u !== "string") return false;
  return /(^|\/)report\//.test(u)
    || /^\/?(products|clients|providers|categories|units|brands|expenses|deposits|quotations|adjustments|transfers|sales|purchases)\?/.test(u)
    || /^\/?returns\/(sale|purchase)\?/.test(u)
    // HRM + Accounting list endpoints (their list pages request these) — cached online and
    // mirrored offline like the rest (kept in sync with warmup.cacheHrmAccountingLists).
    // NOTE: leave_type before leave so the longer name isn't shadowed.
    || /^\/?(employees|departments|designations|attendances|leave_type|leave|holiday|payroll|office_shift|company|accounts|transfer_money)\?/.test(u)
    // Quantity-alerts report uses this non-"report/" endpoint; treat it as a report read so
    // it is cached online and mirrored offline like the rest (kept in sync with warmup.js).
    || /^\/?get_products_stock_alerts\?/.test(u);
}

// The POS invoice endpoint (sales_print_invoice/{id}): its full payload (sale + line items +
// payments + pos settings) is cached online so the invoice modal on the All Sales page can
// still render OFFLINE. Exact-URL match only — each invoice id is its own cache key (we must
// never serve a different sale's invoice as a fallback).
function isInvoiceUrl(u) {
  return typeof u === "string" && /(^|\/)sales_print_invoice\//.test(u);
}

window.axios.interceptors.request.use((cfg) => {
  try {
    var offline = store.getters["offline/isOnline"] === false;
    var method = (cfg.method || "get").toLowerCase();
    if (offline && method === "get") {
      var err = new Error("offline");
      err.__offline = true;
      // AUTH CHECK must genuinely FAIL offline — never be served from the offline cache. Otherwise
      // refreshUserPermissions()'s get_user_auth resolves from cache, its .then() runs, and the
      // offline PIN lock (in the .catch()) is skipped — so the app shows the dashboard instead of
      // the PIN screen. Rejecting WITHOUT a cache-serve flag routes it to the .catch() (which then
      // locks if a PIN is enrolled, or hydrates from elite_auth_cache if not).
      if (/(^|\/)get_user_auth\b/.test(cfg.url)) return Promise.reject(err);
      // For report reads, remember the URL so the response error handler can serve the
      // cached copy (mirroring the online report page) instead of failing.
      if (isReportUrl(cfg.url)) err.__offlineReport = cfg.url;
      else if (isInvoiceUrl(cfg.url)) err.__offlineInvoice = cfg.url;
      // GENERIC offline read: every OTHER GET falls back to its own cached copy too, so ANY
      // list/detail/report screen renders offline — not just the URL patterns above.
      else err.__offlineRead = cfg.url;
      return Promise.reject(err);
    }
  } catch (e) { /* never let the guard break a request */ }
  return cfg;
}, (error) => Promise.reject(error));

// A 403 (the company has the feature disabled, or the user's role lacks the permission) used to
// push the WHOLE app onto a full-page "Not authorized" error screen — jarring and unprofessional,
// especially when a stale sidebar link or a hard-refresh race lands the user on a now-forbidden
// page. Instead: show ONE toast and slide back to the dashboard. Debounced so a page that fires
// several forbidden API calls at once shows a single notice / redirect, not a storm of them.
var _lastForbiddenAt = 0;
function handleForbidden(data) {
  // The mobile scanner (/m) uses a deliberately confined pairing token; a 403 there (e.g. a stray
  // app-wide call) is expected and must not toast "Access denied" or bounce to the dashboard.
  try { if (/^\/m(\/|$)/.test(window.location.pathname)) return; } catch (e) {}
  var now = (typeof performance !== "undefined" && performance.now) ? performance.now() : (+new Date());
  if (now - _lastForbiddenAt < 1500) return;   // collapse a burst of 403s into one notice
  _lastForbiddenAt = now;
  var msg = (data && (data.message || data.error))
    || "You don't have access to this feature.";
  try {
    if (window.Fire && window.Fire.$bvToast) {
      window.Fire.$bvToast.toast(msg, {
        variant: "warning", solid: true, title: "Access denied", autoHideDelay: 4000,
      });
    }
  } catch (e) { /* toast is best-effort — never let it break error handling */ }
  // Leave the forbidden page for a safe one every user can see.
  try {
    if (router.currentRoute && router.currentRoute.path !== "/app/dashboard") {
      router.push("/app/dashboard").catch(function () {});
    }
  } catch (e) { /* ignore */ }
}

axios.interceptors.response.use((response) => {
  // Phase 5: a successful authenticated response means the token works again — clear any
  // "session expired" banner (e.g. the user signed back in in another tab).
  try {
    if (store.getters["offline/offlineSessionExpired"]) {
      store.commit("offline/SET_SESSION_EXPIRED", { expired: false, pending: 0 });
    }
  } catch (e) {}
  // Cache successful report reads (keyed by their exact URL incl. filters/page) so the same
  // report can be re-rendered offline — a mirror of the online page.
  try {
    if (response && response.config && (response.config.method || "get").toLowerCase() === "get") {
      if (isReportUrl(response.config.url)) {
        offlineDbMain.put("refdata", { key: "report:" + response.config.url, data: response.data }).catch(function () {});
      }
      // Mirror the invoice payload too so it re-renders offline (keyed by its exact URL).
      else if (isInvoiceUrl(response.config.url)) {
        offlineDbMain.put("refdata", { key: "invoice:" + response.config.url, data: response.data }).catch(function () {});
      }
      // GENERIC: cache EVERY other successful GET (keyed by its exact URL) so any screen that
      // reads it can render offline. Base-prefix fallback (below) then serves the last view
      // even if the user later tweaks a filter/page. Kept out of the report/invoice branches
      // so their existing keys/behaviour are unchanged.
      else {
        offlineDbMain.put("refdata", { key: "read:" + response.config.url, data: response.data }).catch(function () {});
      }
    }
  } catch (e) { /* never let caching break a response */ }
  return response;
}, (error) => {
  // Offline invoice read → serve the cached invoice payload so the invoice modal renders.
  // Exact-key only: never fall back to a different sale's invoice.
  if (error && error.__offlineInvoice) {
    var invUrl = error.__offlineInvoice;
    return offlineDbMain.get("refdata", "invoice:" + invUrl).then(function (row) {
      if (row && row.data !== undefined) {
        return { data: row.data, status: 200, statusText: "OK (offline cache)", headers: {}, config: error.config || {}, request: {} };
      }
      return Promise.reject(error);
    });
  }
  // Offline report read → serve the cached copy so the report page renders as it did online.
  if (error && error.__offlineReport) {
    var reqUrl = error.__offlineReport;
    var basePrefix = "report:" + reqUrl.split("?")[0];   // e.g. "report:/report/sales"
    var mkResp = function (data) {
      return { data: data, status: 200, statusText: "OK (offline cache)", headers: {}, config: error.config || {}, request: {} };
    };
    return offlineDbMain.get("refdata", "report:" + reqUrl).then(function (row) {
      if (row && row.data !== undefined) return mkResp(row.data);
      // Exact filter/page not cached → fall back to the LAST cached view of this same report
      // (warmed on boot or opened earlier online), so the page still renders offline.
      return offlineDbMain.getAll("refdata").then(function (all) {
        var hit = (all || []).find(function (r) { return r.key && r.key.indexOf(basePrefix) === 0; });
        if (hit && hit.data !== undefined) return mkResp(hit.data);
        return Promise.reject(error);
      });
    });
  }
  // GENERIC offline read → serve this GET's cached copy so ANY screen renders offline.
  // Exact URL first, then the last cached view of the same base URL (query stripped).
  if (error && error.__offlineRead) {
    var readUrl = error.__offlineRead;
    var readBase = "read:" + readUrl.split("?")[0];
    var mkReadResp = function (data) {
      return { data: data, status: 200, statusText: "OK (offline cache)", headers: {}, config: error.config || {}, request: {} };
    };
    return offlineDbMain.get("refdata", "read:" + readUrl).then(function (row) {
      if (row && row.data !== undefined) return mkReadResp(row.data);
      return offlineDbMain.getAll("refdata").then(function (all) {
        var hit = (all || []).find(function (r) { return r.key && r.key.indexOf(readBase) === 0; });
        if (hit && hit.data !== undefined) return mkReadResp(hit.data);
        return Promise.reject(error);
      });
    });
  }
  // A network-level failure (no response) or a DB-down 5xx means the server can't serve
  // us → re-check connectivity so the app flips to OFFLINE immediately (the ping sets the
  // offline flag on a 503), instead of waiting up to one heartbeat interval.
  var status = error && error.response ? error.response.status : 0;
  if (!(error && error.response) || status === 503 || status === 500) {
    try { connectivity.ping(); } catch (e) {}
  }
  if (error.response && error.response.data) {
    if (error.response.status === 401) {
      // Don't bounce to /login while offline — the login page can't load without the
      // server and a hard redirect would blow away the running (cached) SPA.
      if (store.getters["offline/isOnline"] !== false) {
        // Token-expiry reconnect (Phase 5): the server is reachable but the token expired. If
        // offline sales are still queued, DON'T hard-redirect — show a banner so the cashier knows
        // their queued sales are safe and will upload after they sign in (idempotent replay). With
        // nothing queued, this is a normal session expiry → redirect straight to /login as before.
        var pending = 0;
        try { pending = store.getters["offline/offlinePendingCount"] || 0; } catch (e) {}
        if (pending > 0) {
          if (!store.getters["offline/offlineSessionExpired"]) {
            store.commit("offline/SET_SESSION_EXPIRED", { expired: true, pending: pending });
          }
        } else if (!/^\/(m|cp)(\/|$)/.test(window.location.pathname)) {
          // The mobile scanner (/m) authenticates itself with its own pairing Bearer token, and the
          // customer price-check page (/cp) is fully public (no account at all) — neither has a web
          // session, so a 401 from an app-shell boot call must NOT bounce them to /login. They talk
          // only to their own public endpoints; everywhere else keeps the old behaviour.
          window.location.href = '/login';
        }
      }
    }

    // NOTE: an API call returning 404 must NEVER hijack the whole SPA to the full-screen
    // "404 Error!" page. That page is for navigating to a non-existent ROUTE, which Vue Router's
    // own catch-all `*` route already handles. A 404 from an XHR (a failed delete, a record that
    // moved, a background poll like sync-status/update-check that 404s) should be handled by the
    // caller's own .catch (error toast) — NOT by throwing the user off their current page.
    // (Previously `router.push({name:'NotFound'})` here made any such 404 look like a crash.)
    if (error.response.status === 403) {
      handleForbidden(error.response.data);
    }

    return Promise.reject(error.response.data);
  }
  return Promise.reject(error.message);
});

import vSelect from 'vue-select'
Vue.component('v-select', vSelect)
import 'vue-select/dist/vue-select.css';

import '@trevoreyre/autocomplete-vue/dist/style.css';

window.Fire = new Vue();

import Breadcumb from "./components/breadcumb";
import { i18n } from "./plugins/i18n";

Vue.component("breadcumb", Breadcumb);

Vue.config.productionTip = true;
Vue.config.silent = true;
Vue.config.devtools = false;

  new Vue({
    store,
    router,
    VueCookie,
    i18n,
    render: h => h(App),
  }).$mount("#app");
  
