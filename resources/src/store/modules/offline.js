// Offline mode — Phase 2 (reactive state for the UI)
// Vuex module exposing offline status to components (the badge + "Pending Sync" page
// come in Phase 6). Phase 2 provides the data layer; Phase 3+ populate the pending
// count and drive the actual sale flow / auto-sync.

import db from "../../offline/offlineDb";
import { getMeta } from "../../offline/refCache";

// Remember the last known connectivity across reloads. When MySQL/XAMPP is down but the
// network is up, navigator.onLine is still TRUE — so without this, a page reload would
// boot "online", fire real API calls, and hang ~10s each on the dead DB before failing.
// Starting from the persisted state lets the request interceptor short-circuit reads to
// the IndexedDB cache from t=0. The heartbeat ping (raw fetch, not intercepted) re-checks
// within ~1s and flips us back to online the moment the DB returns, so we never get stuck.
const NET_KEY = "elite_net_online";
function readPersistedOnline() {
  try {
    var v = localStorage.getItem(NET_KEY);
    if (v === null) return navigator.onLine;
    return v === "1";
  } catch (e) {
    return navigator.onLine;
  }
}
function persistOnline(v) {
  try { localStorage.setItem(NET_KEY, v ? "1" : "0"); } catch (e) {}
}

const state = {
  online: readPersistedOnline(),
  lastSyncAt: null,
  lastBootstrapAt: null,
  pendingCount: 0,
  syncing: false,
  // Bumped each time an auto/manual sync actually uploads sales — screens watch this
  // to refresh their live records (e.g. Quick Sale reloads product stock).
  lastSyncCompletedAt: null,
  lastSyncedCount: 0,
  // Bumped when the server REFUSES queued offline sales (e.g. offline mode is disabled
  // for this company). Screens watch this to warn the cashier.
  lastSyncRejectedAt: null,
  lastSyncRejectedMsg: "",
  lastSyncRejectedCount: 0,
  // Set when the server REFUSES an entire sync batch up front (HTTP 422), e.g. a super-admin
  // with no site selected — there is no tenant to bind the writes to. Distinct from "rejected":
  // the queued ops are NOT discarded, they simply can't upload until the user acts (select a
  // site), so the pending page shows this as an actionable banner. Cleared on a clean sync.
  lastSyncBlockedAt: null,
  lastSyncBlockedMsg: "",
  // Offline PIN-unlock (Phase 3): when true the app is LOCKED — the full-screen unlock screen
  // is shown, the app shell is not mounted, and the cached session is not hydrated. In-memory
  // only (resets to false on every reload), so a cold offline boot re-locks and requires the PIN
  // again. Set true at boot when offline AND a PIN is enrolled; cleared on a correct PIN.
  locked: false,
  // Token-expiry reconnect (Phase 5): true when the server is reachable but returned 401 while
  // offline sales are still queued — i.e. the Passport token expired during the offline window.
  // Drives a banner asking the user to sign in again; the queued sales upload (idempotently) after
  // re-login. `sessionExpiredPending` snapshots how many were waiting so the banner can name it.
  sessionExpired: false,
  sessionExpiredPending: 0,
};

const getters = {
  isOnline: (s) => s.online,
  offlineLocked: (s) => s.locked,
  offlinePendingCount: (s) => s.pendingCount,
  offlineLastSyncAt: (s) => s.lastSyncAt,
  offlineSyncing: (s) => s.syncing,
  offlineSyncCompletedAt: (s) => s.lastSyncCompletedAt,
  offlineLastSyncedCount: (s) => s.lastSyncedCount,
  offlineSyncRejectedAt: (s) => s.lastSyncRejectedAt,
  offlineSyncRejectedMsg: (s) => s.lastSyncRejectedMsg,
  offlineSyncRejectedCount: (s) => s.lastSyncRejectedCount,
  offlineSyncBlockedAt: (s) => s.lastSyncBlockedAt,
  offlineSyncBlockedMsg: (s) => s.lastSyncBlockedMsg,
  offlineSessionExpired: (s) => s.sessionExpired,
  offlineSessionExpiredPending: (s) => s.sessionExpiredPending,
};

const mutations = {
  SET_ONLINE(s, v) {
    s.online = v;
    persistOnline(v);
  },
  SET_SYNCING(s, v) {
    s.syncing = v;
  },
  SET_PENDING(s, n) {
    s.pendingCount = n;
  },
  SET_META(s, m) {
    s.lastSyncAt = m.lastSyncAt;
    s.lastBootstrapAt = m.lastBootstrapAt;
  },
  SET_SYNC_COMPLETED(s, payload) {
    s.lastSyncCompletedAt = payload.at;
    s.lastSyncedCount = payload.count;
  },
  SET_SYNC_REJECTED(s, payload) {
    s.lastSyncRejectedAt = payload.at;
    s.lastSyncRejectedMsg = payload.message;
    s.lastSyncRejectedCount = payload.count;
  },
  SET_SYNC_BLOCKED(s, payload) {
    s.lastSyncBlockedAt = payload ? payload.at : null;
    s.lastSyncBlockedMsg = payload ? payload.message : "";
  },
  SET_LOCKED(s, v) {
    s.locked = !!v;
  },
  SET_SESSION_EXPIRED(s, payload) {
    s.sessionExpired = !!(payload && payload.expired);
    s.sessionExpiredPending = payload && payload.pending ? payload.pending : 0;
  },
};

const actions = {
  setOnline({ commit }, v) {
    commit("SET_ONLINE", v);
  },
  refreshMeta({ commit }) {
    return getMeta().then((m) => commit("SET_META", m));
  },
  refreshPending({ commit }) {
    // Total items waiting to upload across ALL offline queues: sales, purchases (stock-in),
    // and generic transactions (returns/quotations/expenses/deposits/adjustments/transfers/payments).
    return Promise.all([
      db.count("outbox").catch(() => 0),
      db.count("purchase_outbox").catch(() => 0),
      db.count("op_outbox").catch(() => 0),
    ])
      .then((counts) => commit("SET_PENDING", counts.reduce((a, b) => a + (b || 0), 0)))
      .catch(() => commit("SET_PENDING", 0));
  },
};

export default { namespaced: true, state, getters, mutations, actions };
