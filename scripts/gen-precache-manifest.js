// Regenerate public/precache-manifest.json from the CURRENT build output.
//
// The service worker + main.js precache every route chunk listed here so the whole POS
// works offline after one online visit. Chunk filenames are content-hashed per build
// (webpack `[hash]`), so this MUST run after every build — otherwise the manifest points
// at old filenames that now 404, the current chunks never get cached, and opening an
// un-precached page offline hangs on a dead-network fetch.
//
// Wired into package.json ("production"/"development" run this right after `mix`).

const fs = require("fs");
const path = require("path");

const PUBLIC = path.resolve(__dirname, "..", "public");
const BUNDLE_DIR = path.join(PUBLIC, "js", "bundle");

// Static, non-hashed assets the shell always needs offline (mirror of sw.js install list).
const FIXED = [
  "/js/main.min.js",
  "/css/master.css",
  "/css/pos_print.css",
  "/offline.html",
  "/images/logo.png",
  "/images/favicon.ico",
];

// The CURRENT build hash = the hash of the most-recently-written chunk. All chunks of one
// webpack build share a single [hash], so the newest file's hash identifies this build.
function currentBuildHash() {
  if (!fs.existsSync(BUNDLE_DIR)) return null;
  let newest = null, newestTime = -1;
  fs.readdirSync(BUNDLE_DIR).filter((f) => f.endsWith(".js")).forEach((f) => {
    const t = fs.statSync(path.join(BUNDLE_DIR, f)).mtimeMs;
    if (t > newestTime) { newestTime = t; newest = f; }
  });
  const m = newest && newest.match(/\.([a-f0-9]{8,})\.js$/);
  return m ? m[1] : null;
}

// Delete chunks (and their .LICENSE.txt) left over from PREVIOUS builds. mix doesn't clean the
// bundle dir, so old hashes pile up — and the SW CACHE stamp below would pick a stale one, so the
// service worker never updates and the browser keeps running old code. Pruning fixes that at the root.
function pruneStaleChunks(buildHash) {
  if (!buildHash) return;
  fs.readdirSync(BUNDLE_DIR).forEach((f) => {
    if ((f.endsWith(".js") || f.endsWith(".LICENSE.txt")) && f.indexOf(buildHash) === -1) {
      try { fs.unlinkSync(path.join(BUNDLE_DIR, f)); } catch (e) {}
    }
  });
}

// Only the pages a shop needs WHILE OFFLINE (selling, the daily landing + lookups) are precached
// on install, so the first-load / post-deploy / incognito download stays small. Every OTHER page
// (reports, HR, admin, settings, purchases, etc.) is cached lazily the first time it's opened
// online — the SW fetch handler caches every chunk it fetches — so it still works offline after one
// visit. Shared webpack chunks (numeric ids) + UI-shell chunks are ALWAYS precached because the
// critical pages depend on them.
const CRITICAL = new Set([
  // selling (must work with no internet)
  "quick_sale", "quick_sale_shortcuts", "pos", "pos_draft",
  // product + customer lookup during a sale
  "products", "index_products", "detail_product", "Customers",
  // view recent sales + collect dues offline
  "index_sales", "pending_credit",
  // phone scanner companion
  "scan_mobile", "mobile_sales",
  // landing + app shell / UI infra
  "dashboard", "largeSidebar", "customizer", "vue-perfect-scrollbar",
  "NotFound", "not_authorize", "offline_pending", "security_pin",
]);

// A chunk is precached if it's a shared webpack chunk (numeric id, a dependency of many pages) or
// one of the critical pages above. Non-critical page chunks are left for runtime (on-visit) caching.
function isPrecacheChunk(file) {
  const base = file.replace(/\.[0-9a-f]{8,}\.js$/, "");
  return /^[0-9]+$/.test(base) || CRITICAL.has(base);
}

function bundleChunks() {
  if (!fs.existsSync(BUNDLE_DIR)) return [];
  return fs
    .readdirSync(BUNDLE_DIR)
    .filter((f) => f.endsWith(".js") && isPrecacheChunk(f))
    .map((f) => "/js/bundle/" + f)
    .sort();
}

const buildHashForPrune = currentBuildHash();
pruneStaleChunks(buildHashForPrune);

const chunks = bundleChunks();
const all = chunks.concat(FIXED);
fs.writeFileSync(path.join(PUBLIC, "precache-manifest.json"), JSON.stringify(all));
console.log("precache-manifest.json: " + chunks.length + " chunks + " + FIXED.length + " fixed = " + all.length + " urls");

// Stamp the service worker's CACHE name with THIS build's hash. All bundle chunks share one
// webpack [hash], so every rebuild changes it → the SW file changes → the browser installs a
// fresh SW that re-precaches the CURRENT build and wipes the stale one. This is what prevents
// "ChunkLoadError / chunk 504 offline" after a rebuild (the SW no longer serves stale chunks).
try {
  const m = chunks[0] && chunks[0].match(/\.([a-f0-9]{8,})\.js$/);
  const buildHash = m ? m[1] : null;
  if (buildHash) {
    const swPath = path.join(PUBLIC, "sw.js");
    let sw = fs.readFileSync(swPath, "utf8");
    const next = 'const CACHE = "elitepos-shell-' + buildHash + '";';
    sw = sw.replace(/const CACHE = "elitepos-shell-[^"]*";/, next);
    fs.writeFileSync(swPath, sw);
    console.log("sw.js CACHE stamped: elitepos-shell-" + buildHash);
  } else {
    console.log("sw.js CACHE stamp SKIPPED: could not derive build hash from chunks");
  }
} catch (e) {
  console.log("sw.js CACHE stamp SKIPPED: " + e.message);
}
