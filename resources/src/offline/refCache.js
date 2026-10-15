// Offline mode — Phase 2.3
// Fetches the tenant snapshot (GET /api/pos/offline_bootstrap) while online and caches
// it in IndexedDB so a sale can be built with no internet. Also tracks the "last
// successful sync/revalidation" timestamp that gates the 90-day offline window
// (decision #4 in offline-mode-build-plan.md). Enforcement of the window lives in the
// sale flow (Phase 3); this module just exposes the checks.

import db from "./offlineDb";

// Offline window = 90 days, expressed in hours (the math below works in hours).
export const OFFLINE_WINDOW_HOURS = 24 * 90; // 90 days

const REF_KEY = "bootstrap";
const META_KEY = "meta";

export function getMeta() {
  return db.get("refdata", META_KEY).then(
    (m) => m || { key: META_KEY, lastSyncAt: null, lastBootstrapAt: null }
  );
}
function saveMeta(patch) {
  return getMeta().then((m) =>
    db.put("refdata", Object.assign(m, patch, { key: META_KEY }))
  );
}

// Record a successful contact with the server (bootstrap refresh or outbox drain).
// This is what resets the 90-day window.
export function markSynced(ts) {
  return saveMeta({ lastSyncAt: ts || Date.now() });
}

// Fetch + cache the tenant snapshot. Uses window.axios (baseURL '/api/').
export function refreshBootstrap() {
  return window.axios.get("pos/offline_bootstrap").then((res) => {
    // Only cache a genuine snapshot — never an auth redirect / HTML body.
    if (!res || !res.data || res.data.success !== true) {
      return Promise.reject(new Error("bootstrap: unexpected response"));
    }
    const now = Date.now();
    return db
      .put("refdata", { key: REF_KEY, data: res.data, cachedAt: now })
      .then(() => saveMeta({ lastBootstrapAt: now, lastSyncAt: now }))
      .then(() => res.data);
  });
}

export function getBootstrap() {
  return db.get("refdata", REF_KEY).then((r) => (r ? r.data : null));
}

// True while the device may still make offline sales (within 90 days of the last
// successful sync). Never synced → offline selling is not allowed.
export function withinOfflineWindow() {
  return getMeta().then((m) => {
    if (!m.lastSyncAt) return false;
    const hours = (Date.now() - m.lastSyncAt) / 3600000;
    return hours <= OFFLINE_WINDOW_HOURS;
  });
}

export function hoursLeftInWindow() {
  return getMeta().then((m) => {
    if (!m.lastSyncAt) return 0;
    const left = OFFLINE_WINDOW_HOURS - (Date.now() - m.lastSyncAt) / 3600000;
    return Math.max(0, Math.round(left * 10) / 10);
  });
}
