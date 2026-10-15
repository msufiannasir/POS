// Offline PIN‑Unlock — Phase 1: stateful wrapper.
//
// Glues the pure crypto/state core (`pinLockCore.js`) to the offline DB and the current tenant
// identity. This is the surface the app uses (Settings enrol card, offline unlock screen, the
// auth store's lock/unlock actions). See quary/offline-pin-unlock-plan.md §5–§6.
//
// The PIN record lives in the `pinLock` IndexedDB store (keyPath "identity"), so it is wiped by
// offlineDb.wipeAll() on logout / identity‑change — but NOT by a plain "Lock" (Lock is a Vuex
// state change only; §5). The PIN itself is never stored — only a salted PBKDF2 verifier.

import offlineDb from "./offlineDb";
import core from "./pinLockCore";

const STORE = "pinLock";

// Phase 4: the PIN-derived AES-GCM key for THIS page-load, kept only in memory (a non-extractable
// CryptoKey — never serialized, never in localStorage). Set on enrol() and on a successful verify()
// / unlock; cleared on wipe(). Used to encrypt/decrypt the offline cache at rest.
let sessionKey = null;
// A synchronous "a PIN exists for identity X" marker in localStorage. It holds ONLY the identity
// string (never the PIN or verifier), so it is safe to read synchronously at boot / in the router
// guard to decide whether to SHOW the unlock screen. Actual verification still uses the IndexedDB
// verifier. Cleared on wipe() and on logout/identity-change (it is in auth.js's TENANT_CACHE_KEY_RE).
const PIN_PRESENT_KEY = "elite_pin_identity";

// The identity the offline cache was built for ("<company_id>:<user_id>"), set by the auth store.
// Returns null when unknown (guest / "anon") — you cannot enrol or unlock without a real identity.
function getIdentity() {
  try {
    const id = localStorage.getItem("elite_cache_identity");
    return id && id !== "anon" ? id : null;
  } catch (e) {
    return null;
  }
}

// Synchronous check: is a PIN enrolled for the CURRENT identity? Used by the boot guard and the
// router (they can't await IndexedDB). Kept in sync with the IndexedDB record by enrol()/wipe().
export function pinEnrolledSync() {
  try {
    const id = getIdentity();
    return !!id && localStorage.getItem(PIN_PRESENT_KEY) === id;
  } catch (e) {
    return false;
  }
}

function setPinMarker(id) {
  try { localStorage.setItem(PIN_PRESENT_KEY, id); } catch (e) {}
}
function clearPinMarker(id) {
  try {
    if (!id || localStorage.getItem(PIN_PRESENT_KEY) === id) localStorage.removeItem(PIN_PRESENT_KEY);
  } catch (e) {}
}

function getRecord(identity) {
  return offlineDb.get(STORE, identity).catch(() => null);
}

// Is a PIN enrolled for the CURRENT identity?
export async function isEnrolled() {
  const id = getIdentity();
  if (!id) return false;
  const rec = await getRecord(id);
  return !!(rec && rec.verifier);
}

// Enrol / (re)set the PIN for the current identity. Online action (identity must be known).
// Returns { ok:true } or { ok:false, reason, error }.
export async function enrol(pin) {
  const id = getIdentity();
  if (!id) return { ok: false, reason: "no_identity" };
  const fmt = core.validatePinFormat(pin);
  if (!fmt.ok) return { ok: false, reason: "bad_format", error: fmt.error };
  const salt = core.makeSaltB64();
  const verifier = await core.deriveVerifier(pin, salt);
  await offlineDb.put(STORE, {
    identity: id,
    salt: salt,
    iterations: core.PBKDF2_ITERATIONS,
    verifier: verifier,
    attempts: 0,
    createdAt: Date.now(),
    lastUnlockAt: null,
  });
  setPinMarker(id);
  sessionKey = await core.deriveAesKey(pin, salt); // ready to encrypt the cache immediately
  return { ok: true };
}

// Verify a PIN for the current identity, updating the attempt counter and enforcing lockout.
// Returns:
//   { ok:true }
//   { ok:false, reason:"no_identity" | "not_enrolled" | "locked_out" }
//   { ok:false, reason:"bad_pin", remaining:N }
// On "locked_out" the CALLER (auth store) is responsible for the full cache wipe + online login;
// this module only tracks the count and refuses further checks.
export async function verify(pin) {
  const id = getIdentity();
  if (!id) return { ok: false, reason: "no_identity" };
  const rec = await getRecord(id);
  if (!rec || !rec.verifier) return { ok: false, reason: "not_enrolled" };
  if ((rec.attempts || 0) >= core.MAX_ATTEMPTS) return { ok: false, reason: "locked_out" };

  const matched = await core.verifierMatches(pin, rec.salt, rec.verifier);
  const outcome = core.evaluateAttempt(rec.attempts || 0, matched);
  rec.attempts = outcome.attempts;
  if (matched) {
    rec.lastUnlockAt = Date.now();
    sessionKey = await core.deriveAesKey(pin, rec.salt); // enable cache decrypt for this session
  }
  await offlineDb.put(STORE, rec).catch(() => {});

  if (matched) return { ok: true };
  if (outcome.lockedOut) return { ok: false, reason: "locked_out" };
  return { ok: false, reason: "bad_pin", remaining: outcome.remaining };
}

// Reset the wrong-attempt counter for the current identity. Called after a successful ONLINE
// sign-in — proving identity online clears the offline brute-force lockout so the PIN works
// again on the next offline boot. No-op when not enrolled / no identity. NEVER wipes data.
export async function resetAttempts() {
  const id = getIdentity();
  if (!id) return;
  const rec = await getRecord(id);
  if (rec && rec.verifier && (rec.attempts || 0) !== 0) {
    rec.attempts = 0;
    await offlineDb.put(STORE, rec).catch(() => {});
  }
}

// Attempts left before lockout for the current identity (MAX when not enrolled / no identity).
export async function remainingAttempts() {
  const id = getIdentity();
  if (!id) return core.MAX_ATTEMPTS;
  const rec = await getRecord(id);
  const used = rec && rec.attempts ? rec.attempts : 0;
  return Math.max(0, core.MAX_ATTEMPTS - used);
}

// Change the PIN (Settings). Verifies the old PIN first (a wrong old PIN counts as an attempt).
export async function changePin(oldPin, newPin) {
  const v = await verify(oldPin);
  if (!v.ok) return v;
  return enrol(newPin);
}

// Remove the PIN record for the current identity (e.g. "disable offline PIN" in Settings).
export async function wipe() {
  const id = getIdentity();
  if (!id) return;
  await offlineDb.delete(STORE, id).catch(() => {});
  clearPinMarker(id);
  sessionKey = null;
}

// --- Phase 4: encrypt-at-rest of the offline cache, using the in-memory session key. ----------
// Is the PIN-derived key available this page-load? (true after enrol / a successful unlock)
export function hasSessionKey() {
  return !!sessionKey;
}
export function clearSessionKey() {
  sessionKey = null;
}
// Encrypt/decrypt a string with the session key. encryptCache throws if the key isn't available;
// decryptCache throws on a wrong/mismatched key (GCM auth-tag).
export async function encryptCache(plaintext) {
  if (!sessionKey) throw new Error("No offline session key — enrol or unlock first.");
  return core.encryptWithKey(sessionKey, plaintext);
}
export async function decryptCache(blobB64) {
  if (!sessionKey) throw new Error("No offline session key — unlock first.");
  return core.decryptWithKey(sessionKey, blobB64);
}

// Re-exported for UI (hint text, attempt display, client-side format check).
export const MIN_PIN_LENGTH = core.MIN_PIN_LENGTH;
export const MAX_ATTEMPTS = core.MAX_ATTEMPTS;
export const validatePinFormat = core.validatePinFormat;

export default {
  isEnrolled,
  pinEnrolledSync,
  enrol,
  verify,
  resetAttempts,
  remainingAttempts,
  changePin,
  wipe,
  hasSessionKey,
  clearSessionKey,
  encryptCache,
  decryptCache,
  MIN_PIN_LENGTH,
  MAX_ATTEMPTS,
  validatePinFormat,
};
