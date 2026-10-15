// Offline mode — Phase 2.2
// Tracks REAL connectivity to the API, not just the OS network flag. navigator.onLine
// is true even on Wi-Fi with no internet, so we also run a lightweight heartbeat that
// pings GET /api/ping. Any HTTP response (even 401) means the server is reachable; only
// a network-level failure/timeout counts as offline. Exposes a small observable state
// and lets callers subscribe to online/offline transitions.

import Vue from "vue";

const HEARTBEAT_MS = 20000; // ping cadence while the app is open
const PING_TIMEOUT_MS = 8000;

// The app is served from localhost (XAMPP), which stays reachable even with Wi-Fi off — but
// Chrome flips navigator.onLine to false the moment the NIC drops (Firefox keeps it true).
// Trusting the flag made Chrome wrongly enter offline/cache mode while the local server was
// still perfectly reachable. So for a LOCALHOST deployment we never trust the OS flag: we
// always probe the real server (a local probe returns/fails in ~1ms). For a remote/LAN
// deployment the flag IS a valid fast-offline signal, so we keep honoring it there.
const IS_LOCAL = /^(localhost|127\.0\.0\.1|\[?::1\]?)$/i.test(location.hostname);

// Initial connectivity: reuse the last known state persisted across reloads (same
// "elite_net_online" key the Vuex offline module writes). This matters when MySQL/XAMPP
// is down but the network is up — navigator.onLine is TRUE, so without the persisted hint
// we'd boot "online" and hang on the dead DB. The OS flag still wins when it says OFFLINE
// (no false "online"), and the immediate ping below re-confirms within ~1s either way.
function initialOnline() {
  try {
    var v = localStorage.getItem("elite_net_online");
    if (IS_LOCAL) return v === null ? true : v === "1"; // localhost: ignore OS flag, ping confirms
    if (v === null) return navigator.onLine;
    return navigator.onLine && v === "1";
  } catch (e) {
    return navigator.onLine;
  }
}

// Reactive state other modules/components can read directly.
export const netState = Vue.observable({
  online: initialOnline(),
  lastCheckAt: null,
});

const listeners = [];
export function onChange(cb) {
  listeners.push(cb);
}
function emit(online) {
  listeners.forEach((cb) => {
    try {
      cb(online);
    } catch (e) {
      /* never let a subscriber break the heartbeat */
    }
  });
}

function setOnline(online) {
  const changed = netState.online !== online;
  netState.online = online;
  netState.lastCheckAt = Date.now();
  if (changed) emit(online);
}

// ------------------------------------------------------------------------------------------
// Transient-failure tolerance. The server's /api/ping returns 503 when it thinks the DB is
// unreachable, but its Windows/XAMPP TCP probe (App\Support\DbHealth) can give a SPURIOUS
// false-negative — a single 503 while MySQL is perfectly up. Previously ONE such blip flipped
// the whole app to OFFLINE (blank screens / PIN lock) until the next heartbeat happened to
// succeed. So we now require TWO consecutive failures before declaring offline, and on the
// FIRST failure we schedule a fast re-check (well under the 20s heartbeat) so a GENUINE outage
// is still detected within ~1.5s. Recovery is instant: any single healthy 200 → online at once.
const OFFLINE_FAIL_THRESHOLD = 2;   // consecutive failed pings before we believe we're offline
const RECHECK_MS = 1500;            // fast confirm-probe after the first failure
let _consecutiveFails = 0;
let _recheckTimer = null;

function clearRecheck() {
  if (_recheckTimer) { clearTimeout(_recheckTimer); _recheckTimer = null; }
}

// A ping succeeded → we are definitively online. Reset the failure streak immediately.
function onPingOk() {
  _consecutiveFails = 0;
  clearRecheck();
  setOnline(true);
}

// A ping failed (network error, timeout, 503/500/401, or OS-offline). Only flip the badge to
// OFFLINE once the streak reaches the threshold; a lone blip schedules a quick re-probe instead.
function onPingFail() {
  _consecutiveFails += 1;
  if (netState.online === false || _consecutiveFails >= OFFLINE_FAIL_THRESHOLD) {
    clearRecheck();
    setOnline(false);
    return;
  }
  // First failure while still online: don't flip yet — confirm with one fast re-probe.
  if (!_recheckTimer) {
    _recheckTimer = setTimeout(function () { _recheckTimer = null; ping(); }, RECHECK_MS);
  }
}

// One heartbeat. Resolves true if the API responded with a healthy 200, false otherwise.
export function ping() {
  // The OS network flag is authoritative when it reports OFFLINE (no false negatives):
  // if the device says there is no network, we are offline — even though a server on
  // localhost would still answer the ping. This is what makes the badge flip correctly
  // when the machine is unplugged. When the OS says ONLINE we still confirm with a real
  // request below, because navigator.onLine is true even on Wi-Fi with no internet.
  if (!IS_LOCAL && !navigator.onLine) {
    _consecutiveFails = OFFLINE_FAIL_THRESHOLD; // OS says no network → offline immediately
    clearRecheck();
    setOnline(false);
    return Promise.resolve(false);
  }
  const controller = "AbortController" in window ? new AbortController() : null;
  const timer = controller ? setTimeout(() => controller.abort(), PING_TIMEOUT_MS) : null;
  return fetch("/api/ping", {
    method: "GET",
    credentials: "include",
    headers: { "X-Requested-With": "XMLHttpRequest" },
    signal: controller ? controller.signal : undefined,
    cache: "no-store",
  })
    .then((res) => {
      if (timer) clearTimeout(timer);
      // Online ONLY on a healthy 200. A 503 (DB down) / 500 / 401 means the server can't
      // actually serve requests → treat as a failure so sales queue instead of failing. But
      // one 503 can be a spurious probe blip, so route through the consecutive-failure guard.
      const ok = !!(res && res.ok);
      if (ok) onPingOk(); else onPingFail();
      return ok;
    })
    .catch(() => {
      if (timer) clearTimeout(timer);
      onPingFail();
      return false;
    });
}

let _interval = null;
export function start() {
  window.addEventListener("online", () => ping());
  // On localhost the "offline" event fires when Wi-Fi drops even though the local server is
  // still up — so re-probe instead of blindly declaring offline. Remote deployments trust it.
  window.addEventListener("offline", () => { if (IS_LOCAL) ping(); else setOnline(false); });
  ping(); // immediate check on boot
  if (!_interval) _interval = setInterval(ping, HEARTBEAT_MS);
}
export function stop() {
  if (_interval) {
    clearInterval(_interval);
    _interval = null;
  }
}

export function isOnline() {
  return netState.online;
}
