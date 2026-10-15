# Desktop installer — Split Engine + Data Pack

**Why:** the per-site installer recompresses the identical ~700MB engine (PHP + MariaDB +
Chromium + app/vendor) for EVERY site → ~14 min Inno compile each. The company data is tiny.
So: compress the engine **once**, and make each per-site build package only the small seed +
.env → **seconds** instead of ~15 min. (The `lzma2/fast`+non-solid experiment was reverted —
it made the file 40% bigger with no real speedup, because the payload is thousands of small
vendor files for which solid compression is far better.)

## The two artefacts

### 1. Engine installer — built ONCE  → `Elite-POS-Engine-Setup.exe` (~200MB, solid lzma2)
Everything EXCEPT per-site data/secrets:
- PHPDesktop + `php\` + `mariadb\` binaries + Chromium + `www\` (app code + vendor) + Passport
  oauth keys + launchers + settings.
- `mariadb\data-seed` = an **empty, migrated** datadir (schema only; built by
  `mariadb-install-db` + `php artisan migrate`, NO company seed).
- `www\.env` = template: baked APP_KEY, `SYNC_ROLE=desktop`, empty `CLOUD_SYNC_TOKEN`
  (the data pack overwrites .env with the real per-site one).
- Installer writes `HKCU\Software\ElitePOS\InstallDir` so a data pack can locate the engine.
- Script: `build-engine.ps1`  ·  installer: `engine.iss`  ·  artisan: `engine:build`.

### 2. Data pack — built PER SITE → `Elite-POS-{slug}-Data.exe` (a few MB, SECONDS)
- `php artisan site:export {id}` → `data-seed.sql` (data-only DELETE+INSERT).
- Per-site `.env` (`key:generate` + `SYNC_ROLE=desktop` + `CLOUD_SYNC_BASE_URL` +
  `CLOUD_SYNC_TOKEN`).
- Tiny Inno installer that reads the engine's `InstallDir` from the registry (clear error if
  the engine isn't installed), drops `datapack\data-seed.sql` + `datapack\.env`, and writes
  `datapack\reseed.flag`. Compile of a few MB = seconds.
- Script: `build-datapack.ps1`  ·  installer: `datapack.iss`  ·  artisan: `site:installer`
  (repurposed to build the pack, not the whole thing).

## Runtime glue — `launch.bat` becomes reseed-aware
On launch, after MariaDB is up and before the app window opens:
```
if exist datapack\reseed.flag:
    copy datapack\.env            -> www\.env
    import datapack\data-seed.sql -> elite_pos   (DELETE+INSERT = idempotent re-seed)
    php artisan config:clear
    del datapack\reseed.flag
```
First run still copies the engine's empty-but-migrated `data-seed` → `%APPDATA%\ElitePOS\data`,
then the data pack's SQL populates it. Switching/refreshing a site = install a new data pack
(flag set) → next launch re-seeds. No engine reinstall.

## UX
Company does it once: **(1)** install the Engine, **(2)** run their Data pack. Rebuilding a
site after data changes = re-download just the tiny data pack (seconds to build, fast to send).

## Backend / frontend
- `DesktopController`: engine endpoints (`desktop/engine/status|link|build`,
  `desktop/download/engine`) + per-site endpoints now serve the **data pack** (fast build).
  Keep the stuck-build watchdog + `.done` marker completeness guard from the Oct 8 fix.
- `companies.vue` Download → two-step: "Install Engine (once)" + "Download {site} data".

## Build-time expectations
- Engine: ~14 min, once (or whenever the app code/vendor changes → rebuild engine).
- Data pack: seconds per site. 10 sites = seconds each, not ~2.5 hours of serial compiles.
