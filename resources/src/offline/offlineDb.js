// Offline mode — Phase 2.1
// Minimal Promise wrapper over the browser's native IndexedDB. No external
// dependency (keeps the older laravel-mix/Vue 2 build simple).
//
// Database: "elitepos_offline"
//   refdata (key: "key")          — cached tenant snapshot + meta, keyed by a string.
//   outbox  (key: "client_uuid")  — offline sales waiting to upload.
//   synced  (key: "client_uuid")  — sales that uploaded OK (kept for reprint/audit).

const DB_NAME = "elitepos_offline";
const DB_VERSION = 6;
const STORES = {
  refdata: { keyPath: "key" },
  outbox: { keyPath: "client_uuid" },
  synced: { keyPath: "client_uuid" },
  // Pre-allocated real invoice numbers reserved from the server for offline use.
  numberPool: { keyPath: "Ref" },
  // Offline PURCHASES (stock-in): waiting to upload + already uploaded.
  purchase_outbox: { keyPath: "client_uuid" },
  purchase_synced: { keyPath: "client_uuid" },
  // GENERIC offline op queue (v4): any transaction type (sale_return, quotation, expense,
  // adjustment, transfer, deposit, payments...) as {client_uuid, entity, op, payload, ...}.
  // Drained by opSyncEngine → POST /api/offline/sync_ops. op_synced keeps applied ops.
  op_outbox: { keyPath: "client_uuid" },
  op_synced: { keyPath: "client_uuid" },
  // DEAD-LETTER queue (v5): ops the server PERMANENTLY rejected (missing product/record,
  // validation, business rule) or that exhausted their retry budget. Parked here so they
  // stop re-hitting the DB forever, but retained for audit / manual review instead of being
  // silently lost. Never re-drained.
  op_dead: { keyPath: "client_uuid" },
  // OFFLINE PIN‑UNLOCK (v6): per-identity PIN record { identity, salt, iterations, verifier,
  // attempts, createdAt, lastUnlockAt }. The PIN itself is never stored — only a salted PBKDF2
  // verifier. Wiped by wipeAll() on logout / identity-change (correct); NOT touched by "Lock".
  pinLock: { keyPath: "identity" },
};

// SECURITY (per-tenant cache isolation): the `refdata` store holds readable business data
// (product lists, reports, invoices, the full snapshot, POS data...) cached for offline use.
// Multiple admins may share one browser, so every refdata key is transparently namespaced by
// the current tenant+user identity (`elite_cache_identity` = "<company_id>:<user_id>", set by
// the auth store). An admin therefore only ever reads HIS OWN cached data — even if the
// logout/switch wipe is skipped or raced. Callers keep using plain logical keys ("full_snapshot",
// "read:products?page=1", ...); the prefixing happens here so write and read can never drift.
// Other stores (outbox/synced/numberPool/op_*) are keyed by client_uuid/Ref and hold the current
// user's own queued writes — they are wiped on identity change and are not namespaced here.
const SCOPED_STORE = "refdata";
const SCOPE_SEP = "::";

function scopeId() {
  try {
    return localStorage.getItem("elite_cache_identity") || "anon";
  } catch (e) {
    return "anon";
  }
}

function physicalKey(key) {
  return scopeId() + SCOPE_SEP + key;
}

let _dbPromise = null;

function openDb() {
  if (_dbPromise) return _dbPromise;
  _dbPromise = new Promise((resolve, reject) => {
    if (!("indexedDB" in window)) {
      reject(new Error("IndexedDB is not available in this browser."));
      return;
    }
    const req = window.indexedDB.open(DB_NAME, DB_VERSION);
    req.onupgradeneeded = (e) => {
      const db = e.target.result;
      Object.keys(STORES).forEach((name) => {
        if (!db.objectStoreNames.contains(name)) {
          db.createObjectStore(name, { keyPath: STORES[name].keyPath });
        }
      });
    };
    req.onsuccess = (e) => resolve(e.target.result);
    req.onerror = (e) => reject(e.target.error);
  });
  return _dbPromise;
}

// Run `fn(store)` inside a transaction and resolve with the request result once the
// transaction has committed (so writes are durable before the promise resolves).
function run(storeName, mode, fn) {
  return openDb().then(
    (db) =>
      new Promise((resolve, reject) => {
        const t = db.transaction(storeName, mode);
        const store = t.objectStore(storeName);
        let result;
        const r = fn(store);
        if (r) {
          r.onsuccess = () => {
            result = r.result;
          };
          r.onerror = () => reject(r.error);
        }
        t.oncomplete = () => resolve(result);
        t.onerror = () => reject(t.error);
        t.onabort = () => reject(t.error);
      })
  );
}

export default {
  get(store, key) {
    if (store === SCOPED_STORE) {
      // Read this identity's copy; hand back the plain logical key to the caller.
      return run(store, "readonly", (s) => s.get(physicalKey(key))).then((row) =>
        row ? Object.assign({}, row, { key: key }) : row
      );
    }
    return run(store, "readonly", (s) => s.get(key));
  },
  getAll(store) {
    if (store === SCOPED_STORE) {
      // Return ONLY this identity's rows, with the scope prefix stripped from each key so
      // existing base-prefix scans (e.g. "report:/report/sales") keep working unchanged.
      const prefix = scopeId() + SCOPE_SEP;
      return run(store, "readonly", (s) => s.getAll()).then((rows) =>
        (rows || [])
          .filter((r) => r && typeof r.key === "string" && r.key.indexOf(prefix) === 0)
          .map((r) => Object.assign({}, r, { key: r.key.slice(prefix.length) }))
      );
    }
    return run(store, "readonly", (s) => s.getAll());
  },
  put(store, value) {
    if (store === SCOPED_STORE && value && typeof value.key !== "undefined") {
      const scoped = Object.assign({}, value, { key: physicalKey(value.key) });
      return run(store, "readwrite", (s) => s.put(scoped));
    }
    return run(store, "readwrite", (s) => s.put(value));
  },
  delete(store, key) {
    if (store === SCOPED_STORE) {
      return run(store, "readwrite", (s) => s.delete(physicalKey(key)));
    }
    return run(store, "readwrite", (s) => s.delete(key));
  },
  count(store) {
    return run(store, "readonly", (s) => s.count());
  },
  clear(store) {
    return run(store, "readwrite", (s) => s.clear());
  },
  // SECURITY: clear EVERY offline store. Called when a different user/company logs in on
  // this browser, so no previous tenant's cached reads / snapshots / queued writes can
  // ever be served to the new user offline.
  wipeAll() {
    const names = Object.keys(STORES);
    return Promise.all(names.map((n) => this.clear(n).catch(() => {})));
  },
};
