// Offline stock management — PURCHASES (stock-in), device side.
// Mirrors the offline-sales flow: while offline a purchase is saved to `purchase_outbox`
// with a device client_uuid and optimistically bumps the cached local stock; on reconnect
// the queue drains to POST /api/pos/offline_sync_purchases (idempotent). Kept isolated so
// the online purchase flow is unchanged.

import db from "./offlineDb";
import { withinOfflineWindow, markSynced, getBootstrap } from "./refCache";

function uuidv4() {
  if (window.crypto && window.crypto.randomUUID) return window.crypto.randomUUID();
  return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, (c) => {
    const r =
      window.crypto && window.crypto.getRandomValues
        ? window.crypto.getRandomValues(new Uint8Array(1))[0] & 15
        : Math.floor(Math.random() * 16);
    const v = c === "x" ? r : (r & 0x3) | 0x8;
    return v.toString(16);
  });
}

// Optimistically raise the cached stock snapshot so local stock reflects the purchase
// before it syncs. Best-effort: += quantity per line for the matching product+warehouse.
function applyLocalStockDelta(details, warehouseId) {
  return getBootstrap()
    .then((data) => {
      if (!data || !Array.isArray(data.stock)) return;
      (details || []).forEach((d) => {
        const row = data.stock.find(
          (s) =>
            String(s.product_id) === String(d.product_id) &&
            String(s.warehouse_id) === String(warehouseId) &&
            String(s.product_variant_id || "") === String(d.product_variant_id || "")
        );
        if (row) row.qte = (parseFloat(row.qte) || 0) + (parseFloat(d.quantity) || 0);
      });
      return db.put("refdata", { key: "bootstrap", data, cachedAt: Date.now() });
    })
    .catch(() => {});
}

// Save a purchase made while offline. Returns { ok, ref } or { blocked:true } when the
// 90-day offline window has expired.
export function saveOfflinePurchase(payload) {
  return withinOfflineWindow().then((allowed) => {
    if (!allowed) return { blocked: true };
    const uuid = uuidv4();
    const record = Object.assign({}, payload, {
      client_uuid: uuid,
      purchase_saved_at: Date.now(),
      provisional_ref: "PUR-" + uuid.slice(0, 8).toUpperCase(),
    });
    return db
      .put("purchase_outbox", record)
      .then(() => applyLocalStockDelta(payload.details, payload.warehouse_id))
      .then(() => ({ ok: true, ref: record.provisional_ref }));
  });
}

export function remainingPurchases() {
  return db.count("purchase_outbox").catch(() => 0);
}

// After offline purchases land on the server, force a one-time full refresh so every
// screen (and the cached product stock) reflects the real server state — i.e. local ==
// server. Mirrors syncEngine.scheduleFullRefresh; guarded so it fires at most once, and
// if a sales sync already scheduled a reload the first one simply wins (navigates away).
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

// Drain queued offline purchases to the server (idempotent). Safe to call often.
let _running = false;
export function drainPurchaseOutbox() {
  if (_running) return Promise.resolve({ skipped: true });
  return db.getAll("purchase_outbox").then((items) => {
    if (!items || !items.length) return { synced: 0, empty: true };
    _running = true;
    let _landed = 0;
    return window.axios
      .post("pos/offline_sync_purchases", { purchases: items })
      .then((res) => {
        const results = (res.data && res.data.results) || [];
        return Promise.all(
          results.map((r) => {
            if (r.status === "created" || r.status === "duplicate") {
              _landed++;
              const src = items.find((b) => b.client_uuid === r.client_uuid) || {};
              return db
                .put(
                  "purchase_synced",
                  Object.assign({}, src, {
                    client_uuid: r.client_uuid,
                    server_id: r.server_id,
                    Ref: r.Ref,
                    synced_at: Date.now(),
                  })
                )
                .then(() => db.delete("purchase_outbox", r.client_uuid));
            }
            return Promise.resolve();
          })
        ).then(() => {
          markSynced(Date.now());
          _running = false;
          // Purchases changed server stock → re-pull everything so local matches server.
          if (_landed > 0) scheduleFullRefresh();
          return { done: true };
        });
      })
      .catch(() => {
        _running = false;
        return { error: true };
      });
  });
}
