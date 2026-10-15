// Offline mode — Phase 4 (auto-sync engine)
// Drains the IndexedDB outbox to POST /api/pos/offline_sync whenever the device is
// online. Idempotent by construction: every queued sale carries a client_uuid and the
// server returns created/duplicate/error per sale, so a retry after a lost
// acknowledgement never creates a second sale. Fully automatic — no cashier action.

import db from "./offlineDb";
import { markSynced } from "./refCache";

const BATCH_SIZE = 25;
const INITIAL_BACKOFF = 5000;
const MAX_BACKOFF_MS = 60000;

let _running = false;
let _backoff = INITIAL_BACKOFF;
let _retryTimer = null;
let _store = null; // optional Vuex store for reactive counts/flags

export function bindStore(store) {
  _store = store;
}
function setSyncing(v) {
  if (_store) {
    try {
      _store.commit("offline/SET_SYNCING", v);
    } catch (e) {
      /* store not ready */
    }
  }
}
function refreshCounts() {
  if (_store) {
    try {
      _store.dispatch("offline/refreshPending");
      _store.dispatch("offline/refreshMeta");
    } catch (e) {
      /* ignore */
    }
  }
}

function chunk(arr, n) {
  const out = [];
  for (let i = 0; i < arr.length; i += n) out.push(arr.slice(i, i + n));
  return out;
}

// Upload one batch and reconcile the results into the local stores.
function runBatch(batch, summary) {
  return window.axios.post("pos/offline_sync", { sales: batch }).then((res) => {
    const results = (res.data && res.data.results) || [];
    return Promise.all(
      results.map((r) => {
        // created OR duplicate → the sale is safely on the server; move it out of the
        // outbox into `synced` with its real invoice number (Ref) and server id.
        if (r.status === "created" || r.status === "duplicate") {
          if (r.status === "created") summary.created++;
          else summary.duplicate++;
          const src = batch.find((b) => b.client_uuid === r.client_uuid) || {};
          return db
            .put(
              "synced",
              Object.assign({}, src, {
                client_uuid: r.client_uuid,
                server_id: r.server_id,
                Ref: r.Ref,
                stock_conflict: r.stock_conflict || null,
                synced_at: Date.now(),
              })
            )
            .then(() => db.delete("outbox", r.client_uuid));
        }
        // rejected → the server PERMANENTLY refused this sale (e.g. offline mode is
        // disabled for this company). Retrying will never succeed, so drop it from the
        // outbox and remember the reason to warn the cashier.
        if (r.status === "rejected") {
          summary.rejected++;
          summary.rejectedMsg = r.message || "Offline sale was rejected by the server.";
          return db.delete("outbox", r.client_uuid);
        }
        // error → leave the sale in the outbox so the next drain retries it.
        summary.errored++;
        return Promise.resolve();
      })
    );
  });
}

// Drain the whole outbox once (sequential batches). Safe to call often — it no-ops
// while already running or when the outbox is empty.
export function drainOutbox() {
  if (_running) return Promise.resolve({ skipped: true });
  return db.getAll("outbox").then((items) => {
    if (!items || !items.length) return { synced: 0, empty: true };
    _running = true;
    setSyncing(true);
    const batches = chunk(items, BATCH_SIZE);
    const summary = { created: 0, duplicate: 0, errored: 0, rejected: 0, rejectedMsg: "" };

    return batches
      .reduce((p, b) => p.then(() => runBatch(b, summary)), Promise.resolve())
      .then(() => {
        markSynced(Date.now()); // a successful drain resets the 90-hour window
        _running = false;
        _backoff = INITIAL_BACKOFF;
        setSyncing(false);
        refreshCounts();
        // Sales actually landed on the server → tell the app to refresh live records
        // (Quick Sale reloads stock, the Pending Sync page reloads its tables) AND do a
        // one-time full-site refresh so every other screen (sales lists, dashboard,
        // stock reports) reflects the just-synced sales too.
        if (_store && summary.created + summary.duplicate > 0) {
          try {
            _store.commit("offline/SET_SYNC_COMPLETED", {
              at: Date.now(),
              count: summary.created + summary.duplicate,
            });
          } catch (e) {
            /* store not ready */
          }
          scheduleFullRefresh();
        }
        // Some queued sales were permanently refused by the server (offline disabled
        // for this company) → surface it so the cashier knows they didn't go through.
        if (_store && summary.rejected > 0) {
          try {
            _store.commit("offline/SET_SYNC_REJECTED", {
              at: Date.now(),
              count: summary.rejected,
              message: summary.rejectedMsg,
            });
          } catch (e) {
            /* store not ready */
          }
        }
        if (summary.errored > 0) scheduleRetry(); // some sales failed → try again later
        return summary;
      })
      .catch(() => {
        // Network/other failure mid-drain: keep everything in the outbox and retry.
        _running = false;
        setSyncing(false);
        refreshCounts();
        scheduleRetry();
        return Object.assign({ error: true }, summary);
      });
  });
}

// One-time full page refresh after offline sales upload, so every screen reflects the
// synced data. Delayed so the "Syncing → Online" badge and toast are seen first; runs
// once per page life (after reload, pending is 0 so it won't fire again → no loop).
// Quick Sale's cart is persisted to localStorage, so the reload doesn't lose a bill.
let _refreshScheduled = false;
function scheduleFullRefresh() {
  if (_refreshScheduled) return;
  _refreshScheduled = true;
  try {
    setTimeout(function () {
      if (typeof window !== "undefined" && window.location) window.location.reload();
    }, 2500);
  } catch (e) {
    /* no window (should not happen in the browser) */
  }
}

function scheduleRetry() {
  if (_retryTimer) return;
  _retryTimer = setTimeout(() => {
    _retryTimer = null;
    _backoff = Math.min(_backoff * 2, MAX_BACKOFF_MS);
    drainOutbox();
  }, _backoff);
}

// Manual "Sync Now" (Phase 6 button) — same path as the automatic drain.
export function syncNow() {
  return drainOutbox();
}

// Remove local "Recently synced" log rows whose server sale id is in `ids`. Used when a
// sale is deleted on the Sales page, so it also disappears from the Pending Sync list.
export function forgetSyncedByServerIds(ids) {
  const set = new Set((ids || []).map((x) => String(x)));
  return db
    .getAll("synced")
    .then((rows) =>
      Promise.all(
        (rows || [])
          .filter((r) => set.has(String(r.server_id)))
          .map((r) => db.delete("synced", r.client_uuid))
      )
    )
    .catch(() => {});
}
