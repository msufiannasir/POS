// Offline mode — invoice-number pre-allocation (device side).
// Manages a local pool of REAL invoice numbers reserved from the server, so an offline
// sale can show its final invoice number immediately. Refills automatically while online.

import db from "./offlineDb";

const BLOCK_SIZE = 500; // default reserve size (initial fill)
const TARGET_POOL = 500; // keep the device topped up to this many ready numbers
const DEVICE_KEY = "device";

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

// A stable per-browser id, minted once and cached (criterion 11).
export function getDeviceId() {
  return db.get("refdata", DEVICE_KEY).then((d) => {
    if (d && d.device_id) return d.device_id;
    const id = uuidv4();
    return db.put("refdata", { key: DEVICE_KEY, device_id: id }).then(() => id);
  });
}

export function remaining() {
  return db.count("numberPool").catch(() => 0);
}

// Pop the next real number out of the pool (removes it so it's used once). Returns the
// number string, or null when the pool is empty (caller falls back to provisional).
export function getNext() {
  return db.getAll("numberPool").then((all) => {
    if (!all || !all.length) return null;
    const ref = all[0].Ref;
    return db.delete("numberPool", ref).then(() => ref);
  });
}

// Reserve a block from the server and store it locally. warehouseId lets the server
// resolve the company for a super-admin (normal users resolve via their tenant).
export function reserveBlock(warehouseId, count) {
  return getDeviceId().then((deviceId) =>
    window.axios
      .post("pos/reserve_invoice_numbers", {
        device_id: deviceId,
        count: count || BLOCK_SIZE,
        warehouse_id: warehouseId || null,
      })
      .then((res) => {
        const nums = (res.data && res.data.numbers) || [];
        return Promise.all(nums.map((Ref) => db.put("numberPool", { Ref }))).then(() => nums.length);
      })
  );
}

// Top the pool back up to TARGET_POOL (500). Called on reconnect / page load, so within a
// second or two of coming online the pool is refilled to 500. Safe to call often — a no-op
// when already full or offline (the reserve request just fails and is ignored).
export function refillIfLow(warehouseId) {
  return remaining().then((n) => {
    if (n >= TARGET_POOL) return 0;
    return reserveBlock(warehouseId, TARGET_POOL - n); // reserve exactly enough to reach 500
  });
}
