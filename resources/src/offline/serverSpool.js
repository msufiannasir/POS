// Offline mode — SERVER-SIDE spool backup.
//
// The browser IndexedDB `outbox` is the primary offline store. This module adds a SECOND,
// independent safety copy on the server so a completed sale/purchase is never lost even if
// this browser's storage is cleared (or the PC dies) before it syncs.
//
// When the web server is up but MySQL is down, we also POST each completed transaction to
// the PUBLIC endpoint /api/pos/offline_spool, which appends it to a file on the server.
// Trust without a database: a short APP_KEY-signed ticket is fetched while ONLINE
// (GET /api/pos/offline_ticket) and cached in localStorage; the server verifies it with
// APP_KEY alone (no DB) and takes the company/user from the SIGNED ticket.
//
// BEST-EFFORT BY DESIGN: every failure here is swallowed. The IndexedDB outbox + auto-sync
// engine remain the source of truth; this is pure belt-and-suspenders durability.

const TICKET_KEY = "elite_offline_ticket";

// Fetch a fresh ticket while ONLINE and cache it. Safe to call repeatedly; no-ops on error.
export function refreshTicket() {
  return window.axios
    .get("pos/offline_ticket")
    .then((res) => {
      const t = res && res.data && res.data.ticket;
      if (t) {
        try {
          localStorage.setItem(TICKET_KEY, t);
        } catch (e) {
          /* storage full / disabled — ignore */
        }
      }
      return t || null;
    })
    .catch(() => null);
}

function cachedTicket() {
  try {
    return localStorage.getItem(TICKET_KEY);
  } catch (e) {
    return null;
  }
}

// Best-effort server backup of one completed transaction.
//   type    : "sale" | "purchase"
//   payload : the same record queued to IndexedDB (MUST carry client_uuid)
export function push(type, payload) {
  const ticket = cachedTicket();
  if (!ticket || !payload || !payload.client_uuid) {
    return Promise.resolve(false); // no ticket yet (never went online) or bad payload
  }
  return window.axios
    .post("pos/offline_spool", { ticket: ticket, type: type, payload: payload })
    .then((res) => !!(res && res.data && res.data.ok))
    .catch(() => false); // swallow — IndexedDB outbox is the primary store
}

export default { refreshTicket, push };
