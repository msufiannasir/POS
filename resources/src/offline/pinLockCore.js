// Offline PIN‑Unlock — Phase 1: pure crypto + state core.
//
// This file is written as **CommonJS** on purpose so the SAME source loads unchanged in BOTH:
//   • the webpack / Vue build   → imported by `pinLock.js` (`import core from "./pinLockCore"`)
//   • a plain Node self‑test     → `require("../resources/src/offline/pinLockCore.js")`
// so the unit test exercises the real code, not a copy.
//
// It has NO other dependencies — no `window`, no IndexedDB, no Vue. It only uses the global
// WebCrypto (`crypto.subtle`), which exists in browsers (secure context: https / localhost) and
// in Node 20+ as `globalThis.crypto`. All storage/identity/attempt‑persistence lives in the
// ESM wrapper `pinLock.js`; this core is stateless.
//
// Design (see quary/offline-pin-unlock-plan.md §5):
//   • PBKDF2‑SHA256, 210k iters, 16‑byte random salt. The PIN is NEVER stored.
//   • Domain separation from ONE salt: verifier derives over salt‖0x01, the AES‑GCM key over
//     salt‖0x02 — so the stored verifier can never be used to derive the encryption key.
//   • Strong option (§11‑A = ENCRYPT): AES‑GCM encrypt/decrypt of the offline cache; a wrong PIN
//     fails the GCM auth tag, so decrypt() throwing IS the PIN check.
//   • PIN policy (§11‑B): 6 DIGITS MINIMUM; 5 attempts before lockout.

var PBKDF2_ITERATIONS = 210000;
var MIN_PIN_LENGTH = 6;    // §4.4: 4 digits = 10k combos (trivial); 6 = 1M.
var MAX_ATTEMPTS = 5;      // §11‑B
var KEY_BITS = 256;        // AES‑256‑GCM + 256‑bit verifier
var IV_BYTES = 12;         // AES‑GCM standard nonce
var SALT_BYTES = 16;
var HASH = "SHA-256";

// ---- environment helpers (isomorphic browser / Node) ----------------------------------------

function webcrypto() {
  var c =
    typeof globalThis !== "undefined" && globalThis.crypto
      ? globalThis.crypto
      : typeof crypto !== "undefined"
      ? crypto
      : null;
  if (!c || !c.subtle) {
    throw new Error(
      "WebCrypto (crypto.subtle) is unavailable — a secure context (https or localhost) is required."
    );
  }
  return c;
}

function randomBytes(n) {
  var bytes = new Uint8Array(n);
  webcrypto().getRandomValues(bytes);
  return bytes;
}

function b64encode(bytes) {
  if (typeof Buffer !== "undefined") return Buffer.from(bytes).toString("base64");
  var s = "";
  for (var i = 0; i < bytes.length; i++) s += String.fromCharCode(bytes[i]);
  return btoa(s);
}

function b64decode(str) {
  if (typeof Buffer !== "undefined") return new Uint8Array(Buffer.from(str, "base64"));
  var bin = atob(str);
  var bytes = new Uint8Array(bin.length);
  for (var i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
  return bytes;
}

// One salt, two purposes — append a domain tag byte so verifier-derivation and key-derivation
// use provably different inputs.
function domainSalt(saltBytes, tag) {
  var out = new Uint8Array(saltBytes.length + 1);
  out.set(saltBytes, 0);
  out[saltBytes.length] = tag;
  return out;
}

// Constant-time string compare (equal length only) — avoids leaking the match position via timing.
function constantTimeEqual(a, b) {
  if (typeof a !== "string" || typeof b !== "string" || a.length !== b.length) return false;
  var r = 0;
  for (var i = 0; i < a.length; i++) r |= a.charCodeAt(i) ^ b.charCodeAt(i);
  return r === 0;
}

// ---- KDF -------------------------------------------------------------------------------------

async function pbkdf2Bits(pin, saltBytes, bits) {
  var subtle = webcrypto().subtle;
  var material = await subtle.importKey("raw", new TextEncoder().encode(pin), { name: "PBKDF2" }, false, [
    "deriveBits",
  ]);
  var buf = await subtle.deriveBits(
    { name: "PBKDF2", salt: saltBytes, iterations: PBKDF2_ITERATIONS, hash: HASH },
    material,
    bits
  );
  return new Uint8Array(buf);
}

// ---- public API ------------------------------------------------------------------------------

// A fresh random salt, base64-encoded, to store alongside the verifier.
function makeSaltB64() {
  return b64encode(randomBytes(SALT_BYTES));
}

// PIN policy gate. Returns { ok:true } or { ok:false, error }.
function validatePinFormat(pin) {
  if (typeof pin !== "string") return { ok: false, error: "PIN must be a string." };
  if (!/^[0-9]+$/.test(pin)) return { ok: false, error: "PIN must contain digits only." };
  if (pin.length < MIN_PIN_LENGTH)
    return { ok: false, error: "PIN must be at least " + MIN_PIN_LENGTH + " digits." };
  return { ok: true };
}

// Derive the stored verifier for a (pin, salt). Deterministic for the same inputs.
async function deriveVerifier(pin, saltB64) {
  var salt = b64decode(saltB64);
  var bits = await pbkdf2Bits(pin, domainSalt(salt, 0x01), KEY_BITS);
  return b64encode(bits);
}

// True iff `pin` reproduces the stored `verifierB64` under `saltB64`.
async function verifierMatches(pin, saltB64, verifierB64) {
  var candidate = await deriveVerifier(pin, saltB64);
  return constantTimeEqual(candidate, verifierB64);
}

// Derive the AES-256-GCM cache key from the PIN (domain-separated from the verifier).
async function deriveAesKey(pin, saltB64) {
  var subtle = webcrypto().subtle;
  var salt = b64decode(saltB64);
  var material = await subtle.importKey("raw", new TextEncoder().encode(pin), { name: "PBKDF2" }, false, [
    "deriveKey",
  ]);
  return subtle.deriveKey(
    { name: "PBKDF2", salt: domainSalt(salt, 0x02), iterations: PBKDF2_ITERATIONS, hash: HASH },
    material,
    { name: "AES-GCM", length: KEY_BITS },
    false,
    ["encrypt", "decrypt"]
  );
}

// Encrypt a UTF-8 string with an already-derived AES-GCM CryptoKey → base64(iv‖ciphertext+tag).
// Use this when the key is cached in memory for the session (Phase 4) to avoid re-running PBKDF2.
async function encryptWithKey(key, plaintext) {
  var subtle = webcrypto().subtle;
  var iv = randomBytes(IV_BYTES);
  var ct = new Uint8Array(await subtle.encrypt({ name: "AES-GCM", iv: iv }, key, new TextEncoder().encode(plaintext)));
  var out = new Uint8Array(iv.length + ct.length);
  out.set(iv, 0);
  out.set(ct, iv.length);
  return b64encode(out);
}

// Decrypt base64(iv‖ciphertext) with an AES-GCM CryptoKey → UTF-8 string. THROWS on the wrong key
// (GCM auth-tag failure), so a successful return is itself proof the key (hence PIN) was correct.
async function decryptWithKey(key, blobB64) {
  var subtle = webcrypto().subtle;
  var blob = b64decode(blobB64);
  var iv = blob.slice(0, IV_BYTES);
  var ct = blob.slice(IV_BYTES);
  var pt = await subtle.decrypt({ name: "AES-GCM", iv: iv }, key, ct);
  return new TextDecoder().decode(pt);
}

// Convenience: derive the key from (pin, salt) then encrypt/decrypt. (Used by the self-test.)
async function encryptString(pin, saltB64, plaintext) {
  return encryptWithKey(await deriveAesKey(pin, saltB64), plaintext);
}
async function decryptString(pin, saltB64, blobB64) {
  return decryptWithKey(await deriveAesKey(pin, saltB64), blobB64);
}

// Pure attempt/lockout state transition (kept here so it is unit-testable without IndexedDB).
// Given the current failed-attempt count and whether the PIN matched, return the next state.
function evaluateAttempt(attempts, matched) {
  if (matched) return { ok: true, reason: "ok", attempts: 0, lockedOut: false };
  var next = (attempts || 0) + 1;
  if (next >= MAX_ATTEMPTS) return { ok: false, reason: "locked_out", attempts: next, lockedOut: true };
  return { ok: false, reason: "bad_pin", attempts: next, lockedOut: false, remaining: MAX_ATTEMPTS - next };
}

module.exports = {
  PBKDF2_ITERATIONS: PBKDF2_ITERATIONS,
  MIN_PIN_LENGTH: MIN_PIN_LENGTH,
  MAX_ATTEMPTS: MAX_ATTEMPTS,
  makeSaltB64: makeSaltB64,
  validatePinFormat: validatePinFormat,
  deriveVerifier: deriveVerifier,
  verifierMatches: verifierMatches,
  deriveAesKey: deriveAesKey,
  encryptWithKey: encryptWithKey,
  decryptWithKey: decryptWithKey,
  encryptString: encryptString,
  decryptString: decryptString,
  evaluateAttempt: evaluateAttempt,
  constantTimeEqual: constantTimeEqual,
};
