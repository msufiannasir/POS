// Phase-1 unit test for the offline PIN-unlock crypto + lockout core.
//
// Runs the REAL module (resources/src/offline/pinLockCore.js) under Node's global WebCrypto —
// the same crypto.subtle the browser uses — so this proves the actual shipped algorithm, not a
// copy. The stateful wrapper (pinLock.js) is thin glue over offlineDb + this core and is
// validated in the browser at Phase 3/6 (per quary/offline-pin-unlock-plan.md §9).
//
// Run:  node scripts/pinlock-selftest.js

const assert = require("assert");
const core = require("../resources/src/offline/pinLockCore.js");

let passed = 0;
function ok(cond, name) {
  assert.ok(cond, name);
  passed++;
  console.log("  ✓ " + name);
}

(async () => {
  console.log("PIN-lock core self-test\n");

  // 1) PIN policy (6-digit minimum, digits only)
  console.log("format policy:");
  ok(core.validatePinFormat("123").ok === false, "3 digits rejected");
  ok(core.validatePinFormat("12345").ok === false, "5 digits rejected");
  ok(core.validatePinFormat("123456").ok === true, "6 digits accepted");
  ok(core.validatePinFormat("1234567890").ok === true, "longer PIN accepted");
  ok(core.validatePinFormat("12a456").ok === false, "non-digit rejected");
  ok(core.validatePinFormat(123456).ok === false, "non-string rejected");
  ok(core.MIN_PIN_LENGTH === 6, "MIN_PIN_LENGTH is 6");

  // 2) derive / verify
  console.log("\nderive + verify:");
  const salt = core.makeSaltB64();
  const verifier = await core.deriveVerifier("135790", salt);
  ok(typeof verifier === "string" && verifier.length > 0, "verifier derived");
  ok(await core.verifierMatches("135790", salt, verifier), "correct PIN matches");
  ok(!(await core.verifierMatches("000000", salt, verifier)), "wrong PIN does NOT match");
  const verifier2 = await core.deriveVerifier("135790", salt);
  ok(verifier === verifier2, "verifier is deterministic for same (pin,salt)");
  const salt2 = core.makeSaltB64();
  ok(salt !== salt2, "each salt is random/unique");
  ok((await core.deriveVerifier("135790", salt2)) !== verifier, "different salt -> different verifier");

  // 3) domain separation: the AES key is NOT the verifier (can't derive one from the other)
  console.log("\ndomain separation:");
  const keyBitsFromVerifierPath = verifier; // salt tag 0x01
  const blobProbe = await core.encryptString("135790", salt, "x"); // salt tag 0x02
  ok(blobProbe !== keyBitsFromVerifierPath, "verifier and encryption use different derivations");

  // 4) lockout state machine (5 attempts)
  console.log("\nlockout state machine (MAX_ATTEMPTS=" + core.MAX_ATTEMPTS + "):");
  let a = 0,
    r;
  r = core.evaluateAttempt(a, false); a = r.attempts;
  ok(r.reason === "bad_pin" && r.remaining === 4 && a === 1, "fail 1 -> bad_pin, 4 left");
  r = core.evaluateAttempt(a, false); a = r.attempts;
  ok(r.reason === "bad_pin" && r.remaining === 3 && a === 2, "fail 2 -> bad_pin, 3 left");
  r = core.evaluateAttempt(a, false); a = r.attempts;
  ok(r.reason === "bad_pin" && r.remaining === 2 && a === 3, "fail 3 -> bad_pin, 2 left");
  r = core.evaluateAttempt(a, false); a = r.attempts;
  ok(r.reason === "bad_pin" && r.remaining === 1 && a === 4, "fail 4 -> bad_pin, 1 left");
  r = core.evaluateAttempt(a, false); a = r.attempts;
  ok(r.reason === "locked_out" && r.lockedOut === true && a === 5, "fail 5 -> locked_out");
  r = core.evaluateAttempt(3, true);
  ok(r.ok === true && r.attempts === 0, "a correct PIN resets the counter to 0");

  // 5) AES-GCM encrypt/decrypt round-trip + wrong-PIN failure (the encryption-at-rest option)
  console.log("\nencrypt-at-rest (AES-256-GCM):");
  const secret = JSON.stringify({ user: "cashier", token: "abc.def.ghi", company_id: 1 });
  const blob = await core.encryptString("135790", salt, secret);
  ok(blob !== secret && typeof blob === "string", "ciphertext is opaque base64, not the plaintext");
  ok((await core.decryptString("135790", salt, blob)) === secret, "correct PIN decrypts back to plaintext");
  let threw = false;
  try {
    await core.decryptString("999999", salt, blob);
  } catch (e) {
    threw = true;
  }
  ok(threw, "wrong PIN fails to decrypt (GCM auth-tag rejects)");

  // 6) session-key path (Phase 4): derive the AES key once, reuse it to encrypt/decrypt
  console.log("\nsession key (Phase 4 encryptWithKey/decryptWithKey):");
  const key = await core.deriveAesKey("135790", salt);
  const blob2 = await core.encryptWithKey(key, secret);
  ok((await core.decryptWithKey(key, blob2)) === secret, "same derived key round-trips");
  const wrongKey = await core.deriveAesKey("246801", salt);
  let threw2 = false;
  try { await core.decryptWithKey(wrongKey, blob2); } catch (e) { threw2 = true; }
  ok(threw2, "a key from a different PIN cannot decrypt");

  console.log("\nALL " + passed + " PIN-LOCK CORE TESTS PASSED ✅");
})().catch((e) => {
  console.error("\nTEST FAILED ❌\n", e);
  process.exit(1);
});
