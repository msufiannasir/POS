# Desktop Code Self-Updater — Plan

> Goal: let an installed desktop/local Techsols POS site update its **application code**
> from the live cloud **without reinstalling the 207MB `.exe`**. When a site is online it
> checks the cloud for a newer code version; if one exists it shows an **"Update available"**
> button with a changelog. Clicking it downloads a complete, signed release, applies it on the next
> relaunch **while the app is offline** (duration scales with DB/file size — real progress shown, not
> a fixed time), migrates the DB, and rolls back **code + schema together** on any failure.
>
> Status: **PLAN ONLY — not built.** Stage + verify on **test-pos first**, then promote to
> `elite_pos` (per the standing workflow rule).

---

## Why this is needed
- A desktop install is a `www/` folder (Laravel app + compiled Vue SPA) on top of a bundled
  PHP + MariaDB engine. Today a code fix on the cloud only reaches a shop by **reinstalling the
  whole engine `.exe`** (~207MB, 12–24 min compile + manual redownload per site).
- Shop **data** already lives separately in `%APPDATA%\ElitePOS-<slug>\data` and is seeded once,
  so **code can be replaced without touching data** — exactly what an updater needs.
- `sync:push`/`sync:pull` move **data**, never **code**. This feature is the code counterpart.

## What already exists we can reuse
- **Trusted cloud channel:** `CLOUD_SYNC_BASE_URL` + per-site `CLOUD_SYNC_TOKEN` (Passport).
- **Signed downloads:** `DesktopController` serves large artefacts via short-lived signed URLs
  (`desktop/download/engine|full|{company}`) — same pattern for the code package.
- **Version marker:** `version.txt` at repo root (currently `4.0.8`); dead stock
  `app/Http/Controllers/UpdateController.php` (points at an external vendor — to be repurposed/retired).
- **Relaunch-applies-work pattern:** `launch.bat` already does conditional first-run work via flag
  files (`datapack\reseed.flag`, `%APPDATA%\...\.seeded`). The updater reuses this exact pattern.
- **Sync widget + poll:** the SPA already polls `sync/status` on a 20s timer — the update check
  piggybacks on it, and the "Update available" badge sits next to the existing sync badge.

---

## End-to-end flow
1. **Publish (cloud, super-admin).** Super-admin clicks **"Publish update"**. The cloud:
   - bumps `version.txt`,
   - zips the code package (see *Package contents*),
   - computes a **SHA-256** of the zip,
   - writes a manifest: `{ version, sha256, size, bytes, needs_vendor, changelog, published_at }`.
2. **Check (desktop, when online).** On launch and on the sync poll, the install calls
   `GET /api/code/manifest`. If `manifest.version` > local `version.txt` → SPA shows an
   **"Update available"** badge + the changelog ("what changed").
3. **Click Update (desktop).** The app, while still running:
   - downloads the zip from a signed URL,
   - verifies SHA-256 (reject + no-op on mismatch),
   - extracts into a **staging** dir (`%APPDATA%\ElitePOS-<slug>\update-staging\`),
   - writes `update.flag` (with target version),
   - prompts "Update downloaded — restart to apply (~4–5 min)."
   Download happens while the app runs → **no file locks** on the live `www/`.
4. **Apply on relaunch — app OFFLINE the whole time, progress shown (not a fixed 5 min).** The apply
   runs in `launch.bat` **before the POS server/window opens to the user**, so **no sales or writes can
   happen during the dump→migrate→health-check window** — this is what prevents a dump-restore from
   erasing newer records (see hardening #1). A small splash shows real per-step progress; duration
   scales with DB + file size, it is **not** advertised as a fixed 5 min (hardening #6). Steps, each
   recorded in a **journal file** so a power loss is recoverable (hardening #2):
   - **drain first:** run `offline:replay` so any sales spooled to disk are committed into the DB
     *before* the dump — the dump then contains every sale, and no queued sale is lost on rollback,
   - **precheck:** enough free disk for (DB dump + staged tree); abort cleanly if not,
   - **dump the DB** → `%APPDATA%\ElitePOS-<slug>\db-backup\pre-<version>.sql` (`mysqldump`, this
     site's `DB_PORT`) — the schema rollback anchor (code restore alone can't reverse a migration),
   - **atomic code swap:** the staged tree is a *complete clean* `www`; swap by **directory rename**
     (`www` → `www.bak`, `staging` → `www`) — atomic on NTFS, and it drops obsolete JS/PHP instead of
     overlaying (hardening #3, #7). `.env`, `storage/`, oauth keys are copied into the new tree.
   - `php artisan migrate --force` + `config:clear` + bump the SW cache name (hardening, SW caching),
   - **health checks** (see *Startup + DB checks*): server answers `/api/ping`, `migrate:status`
     shows no pending rows, a trivial authed query succeeds,
   - **on PASS:** flip the local version pointer, journal = DONE, then (and only then) delete
     `www.bak` + the DB dump — backups are **never** deleted before the checks pass,
   - **on FAIL or on resume after a crash mid-apply:** rename `www.bak` → `www` and restore the DB
     dump (`mysql < pre-<version>.sql`), clear `update.flag`, start the old code, log. Rollback is
     **code + schema**, driven by the journal so it is deterministic even after an unclean shutdown.

---

## Package contents — a COMPLETE clean release tree (not an overlay)
The earlier draft shipped a hand-picked allow-list and copied it *over* the live `www/`. That risks
(a) omitting a required file so the update starts broken, and (b) leaving stale files behind. Revised
approach: the package is a **complete, runnable `www` tree**, built from a clean source checkout, and
applied by **replacing the whole directory** (atomic rename), not overlaying.

**Build the package** by exporting all tracked project files (e.g. `git archive HEAD`) minus an
explicit **exclude** list — so bootstrap/, `composer.json`/`composer.lock`, `artisan`, service
providers, autoload files, root scripts, etc. are *all* included by default. The package therefore
represents a full working app; nothing that the app needs can be accidentally omitted.

Always included (because it's a full tree): `app/ bootstrap/ config/ database/ public/ resources/
routes/ storage/{framework,app}/.gitkeep lang/ artisan composer.json composer.lock version.txt` and
**`vendor/`** — see the dependency policy below.

Excluded (install/shop-specific or engine binaries — never overwritten):
- `.env`  ·  live `storage/` contents (logs, spool, **oauth keys**) — carried over from the old tree
- the MariaDB **data** (lives in `%APPDATA%`, never in the package)
- `php/`  `mariadb/`  `ElitePOS.exe`  `settings.json` (engine binaries — a code update never touches them)
- `datapack/`  `sites/*.env`  `current_site.txt`  `.seeded`

**Dependency-change policy (not just `composer.lock`):** default to **shipping `vendor/` in every
release** so the tree is always self-consistent (correctness over a smaller download). The manifest
still records a `vendor_hash`; the desktop may skip re-extracting `vendor/` only when the hash is
unchanged *and* no autoload map changed. Treat "do we need new deps" as a tested policy, not a lone
`composer.lock` diff. Code-only (skip-vendor) is an optimisation applied *after* the full-tree model
is proven — never the default.

Typical size: ~50–100MB code-only; ~200MB on a `needs_vendor` release.

---

## Key decisions (recommended default first)
| Decision | Recommended | Alternative | Notes |
|---|---|---|---|
| Package granularity | **Code-only + auto-vendor when `composer.lock` changes** | Always full `www` (~200MB) | Code-only is fast and covers 95% of releases. |
| When it applies | **On next relaunch, app offline, journaled** | Live while app is open | Offline = no concurrent sales during dump/migrate (no data-loss window); journal = crash-recoverable. Duration varies with size — progress shown, not a fixed 5 min. |
| Package shape | **Complete clean `www` tree, atomic dir-swap** | Overlay an allow-list | Full tree can't omit a needed file; swap drops stale files. |
| Integrity | **SHA-256** of the zip, checked before apply | — | Catches a corrupt/truncated download. Proves *intactness*, **not authorship**. |
| Authenticity | **Signed release manifest** (publisher private key signs `version+sha256`; desktop verifies with a bundled public key) **+ super-admin-only publish** | SHA-256 alone | SHA-256 does not prove *who* published; a signature + authz do. See *Update security*. |
| Rollback | **DB dump + `www.bak`**, restored together on failure; backups kept until health checks pass | code-only backup | Code restore alone can't reverse a migration — the DB snapshot is the true anchor. |
| Who publishes | Super-admin **"Publish update"** button on cloud (authz-gated) | Auto on every deploy | Explicit control + changelog per release. |
| Migrations | `migrate --force` on apply; **must be backward-compatible**, DB dumped first, recovery procedure tested | — | Shop data is local and must survive; recovery must be rehearsed, not assumed. |
| Version source of truth | `version.txt` (semver) | DB row | Already exists; simple to diff. |

---

## Components to build
### Cloud (role = `cloud`)
- `app/Http/Controllers/CodeUpdateController.php`
  - `publish()` — **super-admin-only** (`authorizeForUser` / super-admin gate, same guard as the
    desktop-build + site-purge controllers). Build the complete clean tree (`git archive` + excludes),
    compute SHA-256 (+ `vendor_hash`), **sign the manifest** with the publisher **private key**
    (signs canonical `version|sha256|vendor_hash|size|published_at`), and write **immutable artifacts**
    under `storage/app/code-updates/{version}/` (never overwritten). **Flip the `current` release
    pointer only after the artifact is re-read and re-validated** — so a failed/half publish can't
    leave `current` pointing at a bad or ahead-of-package version (hardening, version handling).
    **Private key lives only on the cloud**, injected from a secret/env — it is **never** placed in
    any installer, package, or desktop file (hardening #4).
  - `manifest()` — token-guarded `GET /api/code/manifest`; returns the **signed** manifest for the
    `current` pointer (immutable per version). Monotonic `version` + `published_at` enable anti-replay.
  - `download()` — short-lived **signed URL** (mirror `DesktopController`) serving the immutable
    artifact for a *specific validated version* — no arbitrary path/version parameters.
- Super-admin UI: a **"Publish update"** button (with changelog textarea) in the super-admin area
  (near the desktop install controls in `companies.vue`, or a dedicated "Updates" panel). The
  publish action is gated by super-admin authorization end-to-end (UI + route + controller).
- Route additions in `routes/api.php`:
  - `GET  code/manifest` (token-auth, desktop reads it)
  - `GET  code/download/{version}` (signed)
  - `POST superadmin code/publish` (super-admin only)

### Desktop / SPA (role = `desktop`)
- Version check folded into the existing sync-status poll (compare cloud manifest vs local
  `version.txt`).
- **"Update available"** badge next to the sync widget (`TopNav.vue`), a modal showing the
  changelog + an **Update now** action.
- `app/Console/Commands/CodeUpdate.php` — `code:update` command. **Order matters — everything is
  verified BEFORE a single file is extracted or applied** (hardening #4):
  1. fetch manifest **only from the configured, trusted cloud host** (pinned `CLOUD_SYNC_BASE_URL` over
     HTTPS; reject any redirect to another host),
  2. **verify the manifest signature** with the **bundled public key** → reject if invalid,
  3. **anti-replay:** reject unless `manifest.version` > local version (no downgrade / no re-apply of
     an older signed release),
  4. download the artifact from the signed URL, **verify SHA-256** against the signed manifest,
  5. only now **extract into staging**, then write `update.flag` + seed the apply `journal`.
  Idempotent; safe to re-run. The desktop holds the **public key only** — it can verify but never sign.
- `app/Http/Controllers/*` **update trigger endpoint** (if the SPA kicks the download): accepts **no
  file path and no caller-supplied version** — it only triggers `code:update` for the server-verified
  `current` release; inputs are validated and the route is auth-gated (hardening, endpoint security).

### launch.bat (the apply step) — crash-safe state machine
- Runs **before** the server/window opens (app offline → no concurrent writes). Driven by a
  **journal** (`%APPDIR%\update-staging\apply.journal` holding the last completed phase) so an
  interrupted apply is resolved deterministically on the next boot, not left half-done:
  ```
  :apply   (entered if update.flag exists OR journal shows an unfinished apply)
    read journal phase; branch to resume / rollback accordingly
    [DRAIN]     php artisan offline:replay            (spooled sales -> DB BEFORE the dump)
    [PRECHECK]  assert free disk >= dump+tree size    (else abort cleanly, no changes)
    [DUMP]      mysqldump -> db-backup\pre-<ver>.sql ; journal=DUMPED
    [SWAP]      ren www www.bak ; ren staging www     (ATOMIC rename, not overlay) ; journal=SWAPPED
                copy old .env/storage/oauth keys into new www
    [MIGRATE]   php artisan migrate --force && config:clear && bump sw cache ; journal=MIGRATED
    [HEALTH]    ping /api/ping + migrate:status clean + smoke query ; journal=HEALTHY
    [COMMIT]    flip version pointer ; journal=DONE ; THEN del www.bak + db-backup + staging
                  (auto-delete is MILESTONE-2-GATED: until crash/restore tests pass, KEEP backups)
    on FAIL or resume-before-DONE:
                ren www.bak www (restore code) ; mysql < pre-<ver>.sql (restore schema)
                clear flag+journal ; start OLD code ; log
  ```
- **robocopy exit codes:** robocopy returns 0–7 on *success* (1=copied, 3=copied+extra, etc.) and
  **≥8 on real failure** — treat `>=8` as failure only, and **verify the copy** (file count / a
  manifest checksum) before proceeding. Do not treat any nonzero as failure. (The swap itself is a
  `ren`, so robocopy is only used to carry `.env`/`storage`/keys into the new tree.)
- **Atomic swap:** `ren` of a directory on the same NTFS volume is atomic — the window where `www`
  doesn't exist is a single metadata op, not a long file-by-file copy that a power cut can bisect.
- **Backups (code + DB) are deleted only after `[HEALTH]` passes and the version pointer is flipped** —
  never before.

### Startup + DB checks (gate for deleting backups)
After the swap + migrate, before the backups are removed, the apply step must prove the new version
actually runs:
1. **Server up:** bundled PHP serves `GET /api/ping` → `{"ok":true}` (DB reachable).
2. **Schema settled:** `php artisan migrate:status` shows **no pending** migrations and no error.
3. **Smoke query:** one trivial authed read (e.g. count of a core table) succeeds — proves the new
   code + new schema agree.
Only when **all three pass** are `www.bak` and the pre-update DB dump deleted. Any failure → full
code+schema rollback (above). These checks are the contract that makes "don't delete the backup
until it passes" enforceable, not aspirational. **Gate:** auto-deletion of the backups is
**Milestone-2-gated** (see *Approval gates*) — until Milestone 2's crash/restore tests pass, apply
**retains** both backups even on PASS and never auto-prunes.

**Restore reliability (hardening #5).** A dump is only a safety net if the restore actually works:
- The dump/restore is **tested against the exact bundled MariaDB version/build** that ships in the
  engine (version skew between dump tooling and the server is a classic restore failure) — part of
  the recovery drill, not assumed.
- The `[PRECHECK]` step aborts before any change if there isn't enough **free disk** for the dump +
  staged tree, so we never fail mid-way for space.
- Migrations are written **expand-then-contract / forward-only-safe** so old code can still run
  against the new schema even if a dump restore is ever skipped; `migrate --force` partial completion
  is covered by the schema restore, which the drill proves on the bundled server.
- **Service-worker / asset cache:** every release bumps the `sw.js` cache name and ships
  content-hashed JS chunks, so a client can't keep running stale cached JS against the new backend
  (same mechanism the branding panel already uses to invalidate the SW).

### Shared
- `version.txt` bumped on publish; read by both sides.

---

## Safety / edge cases
- **File locks:** download + extract happen to a staging dir while the app runs; the swap happens
  at relaunch when the server isn't serving — so no in-use `.php`/`sw.js` lock conflicts.
- **Partial download / power loss:** SHA-256 + signature checks gate apply; `update.flag` is only
  honored if staging is complete, hash-verified, and signature-verified.
- **Code + schema rollback:** any apply-step or health-check failure restores **both** `www.bak`
  (code) **and** the pre-update DB dump (schema) — so a failed migration can't leave the shop
  half-upgraded. The shop launches on the old code against the old schema.
- **Migrations are backward-compatible + recovery-tested:** a shop may skip versions, so migrations
  must not assume a specific prior state beyond the normal chain; **expand-then-contract** style
  (add columns/tables first, drop old ones a release later) so an old-code rollback still runs
  against the new schema if a dump restore is ever skipped. The dump→restore recovery path is part
  of the verification matrix (step 3 below), not assumed to work.
- **Data safety:** the live DB (`%APPDATA%`), `.env`, oauth keys, `storage/spool` are never in the
  package and are explicitly preserved across the swap. Offline/unsynced sales are untouched. The
  pre-update dump is an extra safety net on top of the shop's normal data.
- **Authenticity:** publish is super-admin-gated and the manifest is signed; the desktop verifies
  the signature with a bundled public key, so integrity (SHA-256) and authorship (signature) are
  both proven before any file is swapped.
- **Multi-site PC:** each site folder (`ElitePOS-<slug>`) updates independently with its own DB dump
  (its own `DB_PORT`); the manifest is per-cloud, versions are global to the code so all sites converge.
- **Offline:** no network → no check, no badge, app works normally. Update is strictly opt-in and
  online-only.

## Prerequisites & constraints
- **BLOCKER — cloud endpoints must be live in production before any prod desktop can update.**
  Today `/api/sync/pull` is **404 on `techsolspos.techsolsint.com`** (prod code is stale), so the
  new `code/manifest`, `code/download`, and `code/publish` routes won't exist there either. Until the
  cloud code is deployed to production, the updater's only reachable source is `localhost:8890`
  (same-PC/LAN). **Production desktop installs cannot receive live-cloud updates until this is
  resolved** — the go-live SSH deploy is the gating prerequisite, and packages must then be published
  on (and signed by) the production cloud.
- **Windows-only apply** (`launch.bat` + robocopy + mysqldump/mysql). The cloud publish step is
  OS-agnostic (zip + sign).

---

## Delivery milestones
Built and verified in order; **each milestone is a gate** — the next doesn't start until the current
one's tests pass. Maps the *Build + verify order* below into three approvable chunks.

### Milestone 1 — Safe update prototype  *(approved to build on test-pos)*
Publish and verify a release, download it to test-pos, stage it, and swap the **code only — no DB
schema change**. Proves the trusted end-to-end path before any migration risk is introduced.
- Covers verify steps **1, 2, 3, 9, 10** (minus migrate): cloud publish (immutable + signed),
  `code:update` (trusted-host + signature + anti-replay + SHA-256, verify-before-extract),
  complete-tree swap with no stale files, SPA badge + changelog + progress splash.
- **Explicitly out of scope:** DB snapshot/restore, migrations, journal recovery (Milestone 2).
- Exit criteria: a signed release moves cloud→test-pos→applied code, all reject-paths proven, app
  boots on the new tree with data untouched.

### Milestone 2 — Database migration & recovery  *(gated: not approved until its tests pass)*
Add the parts that touch the database and the crash story: `offline:replay` drain, `mysqldump`
snapshot, **journal-based** apply/recovery, code+schema rollback, and **forced-failure** tests.
- Covers verify steps **4, 5, 6, 7**: journal progression + prune-only-after-HEALTH, power-cut
  resume (mid-SWAP / mid-MIGRATE), no-sales-lost on failed HEALTH, recovery drill on the bundled DB.
- Exit criteria: forced bad-migration and forced power-cut both end with the shop on the old
  version, schema restored, **zero lost sales** — reproducibly.

### Milestone 3 — Production readiness  *(gated: separate go-live blocker)*
Validate against reality: the **real installer + exact bundled MariaDB build**, **multiple local
sites** (per-site port/data), power-loss scenarios at scale, the full security matrix, and the
**production cloud endpoint**.
- Covers verify steps **7 (exact MariaDB), 8 (SW/cache), 11 (promote to elite_pos), 12 (prod)**.
- Exit criteria: all of Milestone 2's guarantees hold on the shipped engine across multi-site, and
  `code/*` is live + signed on `techsolspos.techsolsint.com`.

## Approval gates / verdict
The plan is a sound **technical design**, but its central promise — recovering safely from *any*
interrupted update **without losing sales** — is only proven by implementation + failure testing,
not by the document. Therefore:

- ✅ **Approved:** build **Milestone 1** on test-pos.
- ⛔ **NOT approved until the crash-recovery + DB-restore tests pass (Milestone 2):**
  - production deployment, **and**
  - **automatic deletion of recovery backups** (`www.bak` + `pre-<version>.sql`). Until then the
    apply step must **keep** both backups after a successful update (manual/outside-window cleanup),
    not auto-prune on HEALTH.
- ⛔ **Separate go-live blocker (independent of the above):** the **production cloud endpoint** is
  unavailable (`code/*` 404 on prod) — Milestone 3 cannot complete until the go-live SSH deploy lands.

> Implementation note from this verdict: the "prune backups after HEALTH" behaviour described in
> *launch.bat* and *Startup + DB checks* is **Milestone-2-gated** — ship Milestone 1 with backup
> retention ON (never auto-delete), and only enable auto-prune once Milestone 2's forced-failure and
> power-cut tests pass.

---

## Build + verify order (test-pos first)
1. Cloud `publish` (**super-admin-gated**, non-super-admin refused) → **immutable** artifact +
   **signed** manifest; verify the `current` pointer flips **only** after re-validation, and a
   half/failed publish never advances `current`.
2. `code:update`: verify **trusted-host pin** (reject other host/redirect) → **signature reject**
   (tampered manifest) → **anti-replay reject** (version ≤ local) → **SHA-256 reject** (tampered zip)
   → *only then* extract. Confirm nothing is extracted when any check fails.
3. **Complete-tree check:** apply a release built via `git archive` + excludes on a scratch install;
   confirm the app boots (no missing `bootstrap/`, providers, autoload, root scripts) and **no stale
   JS/PHP** remain after the atomic dir-swap.
4. `launch.bat` apply: verify journal progression DRAIN→DUMP→SWAP→MIGRATE→HEALTH→DONE, backups pruned
   only after HEALTH. **Force a bad migration** → confirm **code + schema** both roll back, shop runs
   old version, data intact.
5. **Power-cut resume:** kill the process mid-SWAP and mid-MIGRATE → relaunch → confirm the journal
   drives a clean rollback (or resume) with **no half-applied state** and no data loss.
6. **No-sales-lost check:** make a sale, then run an update that fails at HEALTH → confirm the restore
   keeps that sale (it was drained into the DB and captured by the dump before migrate).
7. **Recovery drill on the EXACT bundled MariaDB:** restore a `pre-<version>.sql` into a scratch
   bundled DB (same engine build) and confirm the shop runs on it. Also verify the `[PRECHECK]`
   disk-space abort leaves the install untouched.
8. **SW/cache:** confirm the bumped `sw.js` cache + hashed chunks force new JS (no stale client vs
   new backend).
9. SPA badge + changelog: "Update available" only when `current` > local; progress splash shows real
   per-step status (not a fixed timer).
10. Full round-trip on test-pos: publish v4.0.9 → badge → update → offline apply → HEALTH pass →
    version = 4.0.9, data intact, login works offline.
11. Promote to `elite_pos` (migrations + shared bundle), re-verify.
12. **Production prerequisite (BLOCKER):** only after the go-live SSH deploy makes `code/*` reachable
    on `techsolspos.techsolsint.com`, publish + verify a signed release end-to-end against prod.

---

## Review-point traceability (round 2)
| # | Reviewer concern | Where addressed |
|---|---|---|
| 1 | DB rollback could erase newer sales | Apply runs **app-offline** (no writes in the window) + `offline:replay` drains spooled sales into the DB before the dump → *Flow step 4*, verify #6 |
| 2 | Power failure interrupts the update | **Journaled** state machine + **atomic dir-rename** swap + resume/rollback on next boot → *launch.bat*, verify #5 |
| 3 | Code-only package may be incomplete | Ship a **complete clean `www` tree** (`git archive` + excludes), not an allow-list → *Package contents*, verify #3 |
| 4 | Signing keys / authz handling | **Private key cloud-only**, public key on desktop; **verify signature + SHA-256 + anti-replay + trusted host BEFORE extract**; endpoint takes no arbitrary path/version → *CodeUpdateController*, *code:update*, verify #1-2 |
| 5 | Migrations not safely reversible | Restore **tested on the exact bundled MariaDB**, disk `[PRECHECK]`, expand-then-contract migrations → *Restore reliability*, verify #4,#7 |
| 6 | 5-minute restart unrealistic | Duration **not advertised**; real per-step **progress splash**, size-aware → *Flow step 4*, decisions table, verify #9 |
| — | robocopy exit codes | Treat only `>=8` as failure + verify copy; swap itself is `ren` → *launch.bat* |
| — | stale files left behind | Atomic **whole-directory** replace → *Package contents*, *launch.bat*, verify #3 |
| — | dependency detection | **Ship `vendor/` every release** by default; hash-gated skip is an opt-in optimisation → *Dependency-change policy* |
| — | service-worker caching | Bump `sw.js` cache name + hashed chunks per release → *Restore reliability*, verify #8 |
| — | update endpoint security | No arbitrary path/version; auth-gated; triggers only the verified `current` → *code:update* endpoint |
| — | version handling | **Immutable artifacts**; flip `current` pointer only after validation → *CodeUpdateController* |

## Estimate
~1 focused day to build + verify end-to-end on test-pos.
