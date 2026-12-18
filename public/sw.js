// Elite POS service worker — Offline mode Phase 5 (offline app load).
//
// Runtime caching so the app SHELL and its assets open with NO internet after at
// least one online visit. Strategy:
//   • /api/*            → never touched (network only). Offline behaviour is handled
//                         by the app's IndexedDB layer, so the network stays the single
//                         source of truth for API calls — we must not serve stale data.
//   • navigations (SPA) → network-first, fall back to the cached shell when offline.
//   • static assets     → cache-first (incl. hashed route chunks), filled on first load.
//
// Bump CACHE to invalidate everything on the next deploy.

const CACHE = "elitepos-shell-b338f3c790b7c1c8";
const ASSET_RE = /\.(?:js|css|woff2?|ttf|eot|png|jpg|jpeg|gif|svg|webp|ico)$/i;

// Cache-match options used for EVERY lookup.
//  • ignoreSearch: a ?v=<mtime> version query must never cause a miss for a file we have.
//  • ignoreVary:   Apache (mod_deflate) tags assets with `Vary: Accept-Encoding,User-Agent`.
//    Chrome's Cache Storage enforces Vary STRICTLY on match, so the live gzipped request's
//    headers don't match the entry stored at install time → a cached file MISSES → 504 → the
//    app can't boot. (Firefox is lenient, which is why offline worked there but not in Chrome.)
//    These are our own build files, so matching purely by URL is correct and safe.
const MATCH_OPTS = { ignoreSearch: true, ignoreVary: true };

// Served from localhost (XAMPP) → the server is reachable even with Wi-Fi off, yet Chrome
// flips navigator.onLine to false (Firefox keeps it true). So for a localhost deployment we
// must NOT take the cache-only shortcut based on the OS flag — we always try the (instant)
// local network first, exactly like the static-asset branch below already does. A remote/LAN
// deployment keeps trusting the flag so a real network drop still yields instant offline.
const IS_LOCAL = /^(localhost|127\.0\.0\.1|\[?::1\]?)$/i.test(self.location.hostname);

// A network-first request must never STALL the load when the network is dead or slow.
// Race the fetch against a short timeout: resolves to the Response on success, or null on
// failure/timeout so the caller falls back to cache instead of waiting for a TCP timeout.
const NET_TIMEOUT_MS = 2500;
function netOrNull(req, ms) {
  return new Promise((resolve) => {
    let done = false;
    const finish = (v) => { if (!done) { done = true; resolve(v); } };
    const timer = setTimeout(() => finish(null), ms);
    fetch(req).then(
      (res) => { clearTimeout(timer); finish(res); },
      () => { clearTimeout(timer); finish(null); }
    );
  });
}

// Retry a cache lookup a few times over ~1.6s. On a COLD OFFLINE boot the install-time
// precache is still filling Cache Storage (from the browser's HTTP disk cache) when the app
// imports a route chunk — the chunk lands a moment later. Rather than 504 immediately (which
// becomes a ChunkLoadError and can freeze the app), give precache a short grace period to land
// the chunk. Resolves to the cached Response, or null if it never shows up.
function retryCacheMatch(req, tries, gap) {
  return new Promise((resolve) => {
    let n = 0;
    function attempt() {
      caches.match(req, MATCH_OPTS).then((hit) => {
        if (hit) return resolve(hit);
        if (++n >= tries) return resolve(null);
        setTimeout(attempt, gap);
      }, () => {
        if (++n >= tries) return resolve(null);
        setTimeout(attempt, gap);
      });
    }
    setTimeout(attempt, gap);
  });
}

// ── Poison guards (self-healing) ────────────────────────────────────────────
// A deleted/renamed chunk, or an un-authed request, makes the server REDIRECT a .js URL to an
// HTML page (login / SPA shell). That HTML comes back with status 200 after the redirect, so the
// old logic cached and served it UNDER the .js URL → the browser parses HTML as JS → "Unexpected
// token '<'" → the app can't boot and the only escape was Ctrl+F5. These guards make sure an HTML
// (or redirected) response can NEVER be cached or served for an asset request, and scrub any
// poisoned entry a previous build may have left behind. Real cached JS is untouched → offline
// still works exactly as before.
function isHtmlResponse(res) {
  const ct = (res && res.headers && res.headers.get("content-type")) || "";
  return /text\/html/i.test(ct);
}
// A response is a usable ASSET only if it's a real 200 for THIS url (not a redirect) and not HTML.
function isGoodAsset(res) {
  return !!(res && res.status === 200 && !res.redirected && !isHtmlResponse(res));
}
// Find a NON-poisoned cached asset across ALL cache versions; delete any HTML entry found under an
// asset URL so it can never be served again. Returns the good cached Response, or null.
function matchGoodAsset(req) {
  return caches.keys().then((names) => {
    let i = 0;
    function step() {
      if (i >= names.length) return Promise.resolve(null);
      const name = names[i++];
      return caches.open(name).then((c) =>
        c.match(req, MATCH_OPTS).then((hit) => {
          if (hit && !isHtmlResponse(hit)) return hit;          // good JS/CSS → serve it
          if (hit) return c.delete(req, MATCH_OPTS).then(step);  // poisoned HTML → scrub, keep looking
          return step();
        })
      );
    }
    return step();
  });
}
// Like retryCacheMatch, but only accepts a NON-poisoned asset (used during the cold-boot race).
function retryGoodCacheMatch(req, tries, gap) {
  return new Promise((resolve) => {
    let n = 0;
    function attempt() {
      matchGoodAsset(req).then((hit) => {
        if (hit) return resolve(hit);
        if (++n >= tries) return resolve(null);
        setTimeout(attempt, gap);
      }, () => { if (++n >= tries) return resolve(null); setTimeout(attempt, gap); });
    }
    setTimeout(attempt, gap);
  });
}

// The critical assets that MUST be cached for the app to boot offline.
const PRECACHE = ["/offline.html", "/js/main.min.js", "/css/master.css", "/css/pos_print.css"];

// Cache one URL into cache `c`, best-effort (a single failure never rejects the batch).
function cacheOne(c, u) {
  return fetch(u, { cache: "reload" })
    // Shell assets are fixed URLs (incl. offline.html, which IS html) — accept any real 200,
    // but never a redirect (that would be a login/HTML substitute, not the asset itself).
    .then((res) => { if (res && res.ok && !res.redirected) return c.put(u, res); })
    .catch(() => {});
}

// Precache `urls` in batches. Route chunks are content-hashed (immutable), so we let the
// browser reuse its HTTP cache (the page just downloaded many of them) instead of forcing a
// re-download — this makes the whole precache near-instant, so it reliably FINISHES before the
// user goes offline (the fix for "ChunkLoadError 504 offline" when a screen wasn't reached yet).
// Batches (not all 150 at once) keep us under Apache's worker limit.
function cacheChunk(c, u) {
  return fetch(u)
    // Route chunks are JS — only cache a real JS 200, never an HTML redirect for a missing chunk.
    .then((res) => { if (isGoodAsset(res)) return c.put(u, res); })
    .catch(() => {});
}
function cacheAllBatched(c, urls, batch) {
  var i = 0;
  function next() {
    if (i >= urls.length) return Promise.resolve();
    var slice = urls.slice(i, i + batch);
    i += batch;
    return Promise.all(slice.map((u) => cacheChunk(c, u))).then(next);
  }
  return next();
}

self.addEventListener("install", (event) => {
  event.waitUntil(
    caches.open(CACHE).then((c) =>
      // 1) Critical shell assets FIRST (individually, so one failure can't strand the app).
      Promise.all(PRECACHE.map((u) => cacheOne(c, u)))
        // 2) Then precache EVERY lazy route chunk from the manifest so ALL screens work
        // offline (not just visited ones). waitUntil keeps the install alive until done, so
        // this reliably finishes on the online load — fixing the "ChunkLoadError 504 offline".
        .then(() =>
          fetch("/precache-manifest.json", { cache: "no-store" })
            .then((r) => r.json())
            .then((list) => cacheAllBatched(c, list || [], 24))
            .catch(() => {})
        )
    )
  );
  self.skipWaiting();
});

self.addEventListener("activate", (event) => {
  event.waitUntil(
    caches.open(CACHE).then((c) =>
      // Before deleting old caches, MIGRATE any critical asset the new cache is missing from
      // an old cache. This guarantees a version bump can never wipe main.min.js and strand
      // the app offline (the bug that showed "main.min.js 504 (offline)").
      Promise.all(
        PRECACHE.map((u) =>
          c.match(u, MATCH_OPTS).then((hit) => {
            if (hit) return;
            return caches.match(u, MATCH_OPTS).then((old) => { if (old) return c.put(u, old.clone()); });
          })
        )
      ).then(() =>
        // Only prune old caches once THIS build's cache is substantially complete (shell +
        // ~all chunks). If the precache didn't finish (e.g. the user went offline mid-install),
        // KEEP the old caches — the previous coherent build stays fully available via the
        // global caches.match() the fetch handlers use, so the app is never stranded offline.
        Promise.all([
          Promise.all(PRECACHE.map((u) => c.match(u, MATCH_OPTS))),  // is the critical shell cached?
          c.keys(),                                       // how many entries are cached?
        ]).then((r) => {
          const shellComplete = r[0].every(Boolean);
          const chunksLikelyComplete = r[1].length >= 20; // trimmed precache ≈ 30 entries (critical pages + shared chunks)
          if (!(shellComplete && chunksLikelyComplete)) return; // keep old caches as fallback
          return caches.keys().then((names) =>
            Promise.all(names.filter((k) => k !== CACHE).map((k) => caches.delete(k)))
          );
        })
      )
    )
  );
  self.clients.claim();
});

self.addEventListener("fetch", (event) => {
  const req = event.request;
  if (req.method !== "GET") return;

  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return; // ignore cross-origin (e.g. CDN jQuery)
  if (url.pathname.startsWith("/api/")) return; // never cache the API
  // User-uploaded CONTENT (payment proofs, scanned bills, product images, invoices) lives under
  // /images/. It is NOT a build asset, so it must NOT go through the time-boxed JS/CSS asset logic
  // below — a larger image on a slow connection would blow the 2.5s cap → 504 → "the image won't
  // load" (while its direct URL works). Let the browser fetch it normally (HTTP cache still applies).
  if (url.pathname.startsWith("/images/")) return;

  // App navigations (the SPA shell): network-first, cached shell as offline fallback.
  if (req.mode === "navigate") {
    // Server-rendered pages that are NOT part of the offline SPA — login, logout, registration,
    // password reset, the installer/updater. Each is its OWN blade (e.g. /login mounts a separate
    // login.min.js app), NOT a route in the main app (main.min.js). Serving the cached SPA shell
    // (offline.html → main.min.js) for them renders the MAIN app's 404, because its router has no
    // such route — this is the "/login shows 404" bug. You also cannot authenticate offline, so
    // let these ALWAYS go straight to the network (no SW interception, no cached-shell fallback).
    if (/^\/(login|logout|register|password|setup|update)(?:\/|$)/i.test(url.pathname)) {
      return;
    }
    // OFFLINE: serve the cached shell IMMEDIATELY — never wait on a network that isn't
    // there. This is the main fix for slow offline reloads (no dead-network timeout).
    if (!IS_LOCAL && !self.navigator.onLine) {
      event.respondWith(
        caches.match("/offline.html", MATCH_OPTS).then((m) => m || fetch(req).catch(() => new Response("", { status: 504, statusText: "offline" })))
      );
      return;
    }
    // ONLINE (incl. DB-down, where the server serves offline.html fast): prefer the fresh
    // server shell but CAP the wait, so a slow/half-dead network can't stall the load.
    event.respondWith(
      netOrNull(req, NET_TIMEOUT_MS).then((res) => {
        // Good server shell → serve it.
        if (res && res.ok && !res.redirected) return res;
        // The server REDIRECTED this navigation to a server-rendered page — e.g. an
        // unauthenticated visit to `/` or `/app/...` → `/login`. Honor that redirect so the
        // browser actually goes to the auth page. Previously this fell through to the cached SPA
        // shell (offline.html → main.min.js), whose router has no `/login` route, so it rendered
        // the app's 404. That is exactly why the app worked in the DESKTOP window (a session was
        // present, so `/` served the shell with no redirect) but showed "404 Not Found" when
        // opened fresh in a normal browser (no session → redirect → swallowed → 404).
        if (res && res.redirected && res.url) {
          return Response.redirect(res.url, 302);
        }
        // Server up but DB down (500) or network timed out (res === null) → serve the STATIC
        // offline shell so the SPA can still boot from its client-side cache.
        return caches.match("/offline.html", MATCH_OPTS).then((m) => m || res || new Response("", { status: 504, statusText: "offline" }));
      })
    );
    return;
  }

  // The main app bundle: NETWORK-FIRST so an online reload always gets the latest build
  // (hashed route chunks are immutable, but /js/main.min.js keeps the same name across
  // deploys, so cache-first would serve a stale app until the cache was invalidated). Falls
  // back to the cached copy when offline.
  if (url.pathname === "/js/main.min.js") {
    // OFFLINE: serve the cached bundle instantly — the largest asset, so waiting for a dead
    // network here is what made offline reloads crawl. Cache-first when we know we're offline.
    if (!IS_LOCAL && !self.navigator.onLine) {
      // ignoreSearch: the online shell loads main.min.js WITH a ?v=<mtime> version query, but
      // offline.html requests it WITHOUT one. Without ignoreSearch the lookup misses and the
      // app 504s offline even though the bundle IS cached. This is THE offline-boot fix.
      event.respondWith(
        caches.match(req, MATCH_OPTS).then((m) => m || netOrNull(req, NET_TIMEOUT_MS).then((r) => r || new Response("", { status: 504, statusText: "offline" })))
      );
      return;
    }
    // ONLINE: network-first (freshest build) but time-boxed so a slow network falls back to
    // the cached bundle instead of hanging the whole app boot.
    event.respondWith(
      netOrNull(req, NET_TIMEOUT_MS).then((res) => {
        if (isGoodAsset(res)) {
          const c1 = res.clone();
          const c2 = res.clone();
          caches.open(CACHE).then((c) => {
            c.put(req, c1).catch(() => {});
            // ALSO store under the canonical no-query key so offline.html always finds it.
            c.put("/js/main.min.js", c2).catch(() => {});
          }).catch(() => {});
          return res;
        }
        // Network gave HTML/redirect/failure → never serve that as the bundle; fall back to a
        // known-good cached copy (self-healing via matchGoodAsset), else a clean 504.
        return matchGoodAsset(req).then((m) => m || new Response("", { status: 504, statusText: "offline" }));
      })
    );
    return;
  }

  // Static assets (incl. hashed route chunks): cache-first, populate on first successful fetch.
  if (ASSET_RE.test(url.pathname)) {
    event.respondWith(
      // matchGoodAsset: serve a cached hit ONLY if it's real JS/CSS, never a poisoned HTML entry
      // (and scrub the poison on the way). ignoreSearch/ignoreVary so a ?v= query or Apache's Vary
      // header never misses a file we have. This is the self-heal: a bad cache can't strand the app.
      matchGoodAsset(req).then((hit) => {
        if (hit) return hit; // cached chunk → instant (the common path when precached)
        // Cache MISS (or only poisoned entries existed). ALWAYS try the network — TIME-BOXED
        // (netOrNull caps at NET_TIMEOUT_MS), so this never hangs. Do NOT skip this just because
        // navigator.onLine is false: the app may be served from LOCALHOST (XAMPP), still reachable
        // when Wi-Fi is off. Only cache a REAL asset (isGoodAsset) — never an HTML redirect.
        return netOrNull(req, NET_TIMEOUT_MS).then((res) => {
          if (isGoodAsset(res)) {
            const copy = res.clone();
            caches.open(CACHE).then((c) => c.put(req, copy)).catch(() => {});
            return res;
          }
          // Network gave HTML/redirect/failure. NEVER return that for a .js/.css (that is exactly
          // what caused "Unexpected token '<'"). On a cold offline boot the precache may still be
          // landing this chunk — wait briefly and re-check the cache for a GOOD asset before giving
          // up with a clean 504 (→ ChunkLoadError, which the app's router.onError retries).
          return retryGoodCacheMatch(req, 4, 400).then(
            (late) => late || new Response("", { status: 504, statusText: "offline" })
          );
        });
      })
    );
  }
});
