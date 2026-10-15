// Offline mode — generic op QUEUE helper.
//
// A screen calls offlineOps.queue(entity, 'create', payload) instead of its axios POST when
// the device is offline. The op is stored in IndexedDB `op_outbox` with a device-minted
// client_uuid (idempotency key) and — best-effort — mirrored to the server spool file for
// durability. opSyncEngine drains it to /api/offline/sync_ops on reconnect.
//
// `payload` MUST be exactly what the online screen would POST to its create endpoint, so the
// server can replay it through the same store() controller unchanged (see OfflineEntities).

import db from "./offlineDb";
import serverSpool from "./serverSpool";
import { drainOps } from "./opSyncEngine";
import { netState } from "./connectivity";

// PREVENTION GUARD (poison-op DB hammer): build the set of product ids this device KNOWS to
// exist, from its offline caches. Authoritative source is the full snapshot; per-warehouse
// product lists are a fallback for devices that only warmed specific POS/create screens.
// Returns a Set of numeric ids, or null when nothing is cached (→ can't verify, don't block).
function knownProductIds() {
  return db
    .getAll("refdata")
    .then(function (rows) {
      var ids = new Set();
      (rows || []).forEach(function (row) {
        if (!row || !row.data) return;
        var key = String(row.key || "");
        // full_snapshot: data.products[]. Per-warehouse lists (pos_products_/quotation_products_/
        // adjustment_products_/transfer_products_/purchase_products_): data is the array itself.
        var list = Array.isArray(row.data.products)
          ? row.data.products
          : /products/i.test(key) && Array.isArray(row.data)
          ? row.data
          : null;
        if (!list) return;
        list.forEach(function (p) {
          var id = p && (p.id != null ? p.id : p.product_id);
          if (id != null && id !== "") ids.add(Number(id));
        });
      });
      return ids.size ? ids : null;
    })
    .catch(function () {
      return null;
    });
}

// Build the set of product/variant CODES this device KNOWS, from its offline caches. Used to
// catch a duplicate product code at OFFLINE creation time — the DB can't be asked while offline,
// and a colliding code would be permanently rejected at sync (and the product lost). Authoritative
// source is the full snapshot (data.products[].code + data.product_variants[].code); per-warehouse
// product lists are a fallback. Returns a Set of normalised code strings, or null when nothing is
// cached (→ can't verify, don't block; the sync-time server validation still covers it).
function knownProductCodes() {
  return db
    .getAll("refdata")
    .then(function (rows) {
      var codes = new Set();
      var add = function (c) {
        if (c == null) return;
        var s = String(c).trim().toLowerCase();
        if (s !== "") codes.add(s);
      };
      (rows || []).forEach(function (row) {
        if (!row || !row.data) return;
        var key = String(row.key || "");
        // full_snapshot: data.products[] + data.product_variants[].
        if (Array.isArray(row.data.products)) row.data.products.forEach(function (p) { if (p) add(p.code); });
        if (Array.isArray(row.data.product_variants)) row.data.product_variants.forEach(function (v) { if (v) add(v.code); });
        // Per-warehouse product lists (pos_products_/quotation_products_/...): data is the array.
        if (/products/i.test(key) && Array.isArray(row.data)) {
          row.data.forEach(function (p) { if (p) add(p.code); });
        }
      });
      return codes.size ? codes : null;
    })
    .catch(function () {
      return null;
    });
}

// Is this product code already used by a product/variant this device knows about? Resolves true
// only when we have a cache AND the (case-insensitive) code is in it. Fail-open (resolves false)
// when there's nothing to check against — the server re-validates on sync regardless.
export function productCodeTaken(code) {
  var wanted = String(code == null ? "" : code).trim().toLowerCase();
  if (wanted === "") return Promise.resolve(false);
  return knownProductCodes().then(function (codes) {
    return !!(codes && codes.has(wanted));
  });
}

// Return the list of product ids referenced by a payload's line items that are NOT in `known`.
// Only positive whole ids are checked — temp ids minted for offline-created products (non-numeric
// / non-positive) are left alone so a future offline-create flow isn't blocked.
function unknownProductIds(payload, known) {
  if (!known) return [];
  var details = payload && Array.isArray(payload.details) ? payload.details : null;
  if (!details) return [];
  var missing = [];
  details.forEach(function (line) {
    if (!line) return;
    var raw = line.product_id != null ? line.product_id : line.product && line.product.id;
    var id = Number(raw);
    if (!Number.isInteger(id) || id <= 0) return; // skip temp/unknown-shaped ids
    if (!known.has(id)) missing.push(id);
  });
  return missing;
}

// RFC-4122 v4 UUID (same approach as quick_sale.vue).
function uuidv4() {
  if (window.crypto && window.crypto.randomUUID) return window.crypto.randomUUID();
  return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, function (c) {
    const r =
      window.crypto && window.crypto.getRandomValues
        ? window.crypto.getRandomValues(new Uint8Array(1))[0] & 15
        : Math.floor(Math.random() * 16);
    const v = c === "x" ? r : (r & 0x3) | 0x8;
    return v.toString(16);
  });
}

// Queue one offline transaction. Returns the stored record (incl. its client_uuid).
// Rejects (before storing) if a line references a product this device doesn't know exists —
// preventing a "poison op" that could never sync and would re-hit the DB forever.
export function queue(entity, op, payload) {
  const record = {
    client_uuid: uuidv4(),
    entity: entity,
    op: op || "create",
    payload: payload,
    created_at: Date.now(),
    status: "pending",
    attempts: 0,
    last_error: null,
    depends_on: [], // reserved for Phase 2 (offline-created master data ordering)
  };

  // PREVENTION: for line-item creates, verify every referenced product exists in the device's
  // offline cache BEFORE queuing. A missing product would be permanently rejected at sync
  // (the server backstop) and, before the sync fix, retried against the DB forever. Blocking
  // it here means the bad op is never created in the first place. Fail-open when we have no
  // cache to check against (can't verify → don't stop the sale; the sync-time guard covers it).
  const gate =
    (record.op === "create" && payload && Array.isArray(payload.details))
      ? knownProductIds().then(function (known) {
          const missing = unknownProductIds(payload, known);
          if (missing.length) {
            const err = new Error(
              "A product in this transaction is no longer available on this device (id " +
                missing.join(", ") +
                "). Reconnect to refresh your data, then try again."
            );
            err.code = "OFFLINE_UNKNOWN_PRODUCT";
            err.missing = missing;
            throw err;
          }
        })
      : Promise.resolve();

  return gate
    .then(function () {
      return db.put("op_outbox", record);
    })
    .then(function () {
    // Belt-and-suspenders: also back the op up to the server spool file, so it survives
    // even if this browser's storage is wiped before it syncs. Fire-and-forget.
    try {
      serverSpool.push(entity, Object.assign({ client_uuid: record.client_uuid }, payload));
    } catch (e) {
      /* ignore */
    }
    // If we're actually online (e.g. only the DB blipped), try to drain immediately.
    if (netState && netState.online) {
      drainOps();
    }
    return record;
  });
}

export default { queue, productCodeTaken };
