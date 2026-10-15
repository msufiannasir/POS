// Offline mode — GENERIC op-sync engine.
//
// Drains the IndexedDB `op_outbox` (any transaction type: sale_return, quotation, expense,
// adjustment, transfer, deposit, payments...) to POST /api/offline/sync_ops whenever the
// device is online. Idempotent by construction: every op carries a client_uuid and the
// server returns created/duplicate/error per op (deduped via offline_op_log), so a retry
// after a lost acknowledgement never applies an op twice. Modeled on syncEngine.js (sales).

import db from "./offlineDb";
import { markSynced } from "./refCache";

const BATCH_SIZE = 25;
const INITIAL_BACKOFF = 5000;
const MAX_BACKOFF_MS = 60000;
// Backstop: an op that keeps failing transiently this many times is parked to the dead-letter
// queue so a stuck op can NEVER loop forever re-hitting the DB (the "DB is down" symptom).
const MAX_ATTEMPTS = 5;

let _running = false;
let _backoff = INITIAL_BACKOFF;
let _retryTimer = null;
let _store = null;

export function bindStore(store) {
  _store = store;
}
function refreshCounts() {
  if (_store) {
    try {
      _store.dispatch("offline/refreshPending");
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

// Move a permanently-failing op out of the outbox into the dead-letter store, so it stops
// re-hitting the DB on every drain. Retained (not deleted) for audit / manual review.
function parkDead(src, reason) {
  return db
    .put(
      "op_dead",
      Object.assign({}, src, {
        status: "dead",
        last_error: reason || "permanently rejected",
        dead_at: Date.now(),
      })
    )
    .then(() => db.delete("op_outbox", src.client_uuid));
}

// Upload one batch and reconcile results into op_synced / op_outbox.
function runBatch(batch, summary) {
  // Send only what the server needs; extra local fields stay in IndexedDB.
  const ops = batch.map((b) => ({
    client_uuid: b.client_uuid,
    entity: b.entity,
    op: b.op || "create",
    payload: b.payload,
  }));
  return window.axios.post("offline/sync_ops", { ops: ops }).catch((err) => {
    // WHOLE-BATCH refusal (HTTP error, no per-op results). The common case is a super-admin with
    // NO site selected: the server returns 422 {success:false, message} because there is no tenant
    // to bind the writes to, so nothing can be applied. Surface that message on the pending page so
    // the user knows to act, instead of the ops silently sitting "Waiting". The ops STAY in the
    // outbox and will upload once the block clears (selecting a site reloads and re-drains).
    const resp = err && err.response;
    // The tenant refusal ("No tenant is bound … select a site first") can reach us EITHER as a
    // real 422 response OR — depending on the app's global axios error handling — as a
    // response-less error whose message carries the server text. Detect BOTH so the "select a
    // site first" banner reliably shows on the pending page instead of the op silently sitting
    // "Waiting".
    const errMsg = (resp && resp.data && resp.data.message) || (err && err.message) || "";
    const tenantBlocked = (resp && resp.status === 422) || /no tenant|select a site/i.test(errMsg);
    if (tenantBlocked && _store) {
      const msg = /no tenant|select a site/i.test(errMsg)
        ? errMsg
        : "This offline sync was refused — select a site first, then sync.";
      try {
        _store.commit("offline/SET_SYNC_BLOCKED", { at: Date.now(), message: msg });
      } catch (e) {
        /* store not ready */
      }
    }
    throw err; // let drainOps() schedule its normal retry; ops remain queued
  }).then((res) => {
    // A batch got through → any earlier "blocked" reason is stale, clear the banner.
    if (_store) {
      try {
        _store.commit("offline/SET_SYNC_BLOCKED", null);
      } catch (e) {
        /* store not ready */
      }
    }
    const results = (res.data && res.data.results) || [];
    return Promise.all(
      results.map((r) => {
        if (r.status === "created" || r.status === "duplicate") {
          if (r.status === "created") summary.created++;
          else summary.duplicate++;
          const src = batch.find((b) => b.client_uuid === r.client_uuid) || {};
          return db
            .put(
              "op_synced",
              Object.assign({}, src, {
                client_uuid: r.client_uuid,
                target_id: r.target_id || null,
                synced_at: Date.now(),
              })
            )
            .then(() => db.delete("op_outbox", r.client_uuid));
        }
        const src = batch.find((b) => b.client_uuid === r.client_uuid);
        // rejected → the server PERMANENTLY refused this op (missing product/record, validation,
        // business rule). Retrying will NEVER succeed, so move it to the dead-letter queue instead
        // of leaving it to re-hit the DB forever. This is the fix for the poison-op DB hammer.
        if (r.status === "rejected") {
          summary.rejected++;
          summary.rejectedMsg = r.message || "An offline change was rejected by the server.";
          return src ? parkDead(src, r.message) : Promise.resolve();
        }
        // error → transient (DB was momentarily down/contended). Leave it in the outbox to retry,
        // but count attempts: after MAX_ATTEMPTS give up and park it dead as a safety backstop so
        // no op can loop indefinitely even if the server never classifies it as permanent.
        summary.errored++;
        if (src) {
          src.status = "error";
          src.last_error = r.message || "sync error";
          src.attempts = (src.attempts || 0) + 1;
          if (src.attempts >= MAX_ATTEMPTS) {
            summary.rejected++;
            summary.rejectedMsg =
              "An offline change kept failing to sync and was set aside after " +
              MAX_ATTEMPTS +
              " attempts.";
            return parkDead(src, src.last_error);
          }
          return db.put("op_outbox", src);
        }
        return Promise.resolve();
      })
    );
  });
}

// Drain the whole op_outbox once (sequential batches). No-ops while running or when empty.
export function drainOps() {
  if (_running) return Promise.resolve({ skipped: true });
  return db.getAll("op_outbox").then((items) => {
    if (!items || !items.length) return { synced: 0, empty: true };
    _running = true;
    const batches = chunk(items, BATCH_SIZE);
    const summary = { created: 0, duplicate: 0, errored: 0, rejected: 0, rejectedMsg: "" };

    return batches
      .reduce((p, b) => p.then(() => runBatch(b, summary)), Promise.resolve())
      .then(() => {
        markSynced(Date.now()); // a successful drain resets the offline window
        _running = false;
        _backoff = INITIAL_BACKOFF;
        refreshCounts();
        // Ops landed on the server → refresh other screens once so lists reflect them.
        if (_store && summary.created + summary.duplicate > 0) {
          scheduleFullRefresh();
        }
        // Some ops were permanently rejected / given up on → surface it so the user knows
        // those offline changes did NOT go through (mirrors the sales engine).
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
        // Only reschedule when something is still RETRYABLE. Rejected ops are gone from the
        // outbox now, so this no longer spins on a poison op.
        if (summary.errored > 0) scheduleRetry();
        return summary;
      })
      .catch(() => {
        _running = false;
        refreshCounts();
        scheduleRetry();
        return Object.assign({ error: true }, summary);
      });
  });
}

let _refreshScheduled = false;
function scheduleFullRefresh() {
  if (_refreshScheduled) return;
  _refreshScheduled = true;
  try {
    setTimeout(function () {
      if (typeof window !== "undefined" && window.location) window.location.reload();
    }, 2500);
  } catch (e) {
    /* no window */
  }
}

function scheduleRetry() {
  if (_retryTimer) return;
  _retryTimer = setTimeout(() => {
    _retryTimer = null;
    _backoff = Math.min(_backoff * 2, MAX_BACKOFF_MS);
    drainOps();
  }, _backoff);
}

export function syncNowOps() {
  return drainOps();
}
