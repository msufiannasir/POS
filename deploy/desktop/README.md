# Elite POS — Desktop App (`.exe`) Build Guide

Packages Elite POS as a **downloadable Windows desktop app**: one `.exe` installer, bundles
PHP 8.3 + MariaDB + Chromium, runs **offline** on a local database, and syncs to the cloud
when online. The **online browser version keeps working too** — same codebase, two delivery modes.

> Build artifacts live under `deploy/desktop/`. The heavy binaries are downloaded into
> `deploy/desktop/build/` (git-ignored — don't commit them).

---

## What's in this folder
| File | Purpose |
|---|---|
| `settings.json` | PHPDesktop config (window + mini web server → `www/public`, routes 404→`index.php`) |
| `php.ini` | Correct PHP 8.3 extensions for Laravel (the bundled default was broken) |
| `env.desktop` | The app's `.env` for the desktop build (points at bundled MariaDB on port 3307) |
| `my.ini` | Bundled MariaDB config |
| `launch.bat` | Starts MariaDB → opens the app → stops MariaDB on close |
| `launch.vbs` | Runs `launch.bat` with no console window (shortcuts point here) |
| `build.ps1` | **Assembles everything** into `build/dist/ElitePOS` |
| `installer.iss` | **Inno Setup** script → `build/dist/Elite-POS-Setup.exe` |
| `build/phpdesktop.zip`, `build/mariadb.zip` | Downloaded binaries (PHPDesktop 130.1 + MariaDB 10.11) |

---

## One-time prerequisites
1. **Binaries** (already downloaded in `build/`):
   - `phpdesktop.zip` → extracted to `build/phpdesktop/phpdesktop-chrome-130.1-php-8.3/`
   - `mariadb.zip` (MariaDB 10.11 winx64)
   - Re-download if missing:
     - PHPDesktop: https://github.com/cztomczak/phpdesktop/releases (chrome-v130.1, php-8.3)
     - MariaDB: https://archive.mariadb.org/mariadb-10.11.9/winx64-packages/mariadb-10.11.9-winx64.zip
2. **Inno Setup** (for packaging the installer): https://jrsoftware.org/isdl.php → install (gives `iscc.exe`).
3. **(optional) `seed.sql`** — a MySQL dump of the database the desktop should ship with. If absent,
   `build.ps1` runs `php artisan migrate` to create an empty schema. See "Database seeding" below.

---

## Build steps
```powershell
cd C:\xampp\htdocs\elite\deploy\desktop

# 1) Assemble PHPDesktop + app + MariaDB  ->  build\dist\ElitePOS
powershell -ExecutionPolicy Bypass -File build.ps1

# 2) Test it (opens the app window; launch.bat shows the console for debugging)
build\dist\ElitePOS\launch.bat

# 3) Package the installer  ->  build\dist\Elite-POS-Setup.exe
"C:\Program Files (x86)\Inno Setup 6\iscc.exe" installer.iss
```
Result: **`build\dist\Elite-POS-Setup.exe`** — the file the Download button serves.

---

## Database seeding (what data the app ships with)
- **Generic installer (recommended):** ship an empty/base schema; each shop pulls **their** data on
  first online run via the cloud snapshot (`offline/full_snapshot`). Keeps ONE installer for all sites.
- **Per-company pre-seed:** export that company's data and put it in `deploy/desktop/seed.sql` before
  building, to ship the installer already filled with their products/customers. (Heavier — one build per site.)

Export a clean template from the cloud/local DB:
```
mysqldump -u <user> -p <database> > deploy\desktop\seed.sql
```

---

## Wiring the "Download" button (super-admin → serve the installer)
The Sites → ⬇ Download action should offer the installer file. Two parts:

1. **Host the installer.** Put `Elite-POS-Setup.exe` somewhere downloadable, e.g.
   `public/downloads/Elite-POS-Setup.exe` on the cloud server (or a storage/CDN URL).

2. **Backend route (super-admin only)** — `routes/api.php`, inside the `super_admin` group:
   ```php
   Route::get('companies/{id}/desktop-installer', 'SuperAdmin\CompanyController@desktopInstaller');
   ```
   ```php
   // CompanyController@desktopInstaller — streams the installer (optionally per-company)
   public function desktopInstaller($id) {
       $path = public_path('downloads/Elite-POS-Setup.exe');
       abort_unless(is_file($path), 404, 'Installer not built yet.');
       return response()->download($path, 'Elite-POS-Setup.exe');
   }
   ```

3. **Frontend** — in the install modal (`superadmin/companies.vue`), add a primary button:
   ```html
   <b-button variant="primary" block :href="axios.defaults.baseURL + '/super-admin/companies/' + installRow.id + '/desktop-installer'">
     ⬇ Download desktop installer (.exe)
   </b-button>
   ```
   (Clicking it triggers the browser's normal file-download popup — the behaviour you want.)

---

## Offline + cloud sync (the rest of the feature)
The desktop app reuses the existing offline engine. See `desktop-pos-sync-plan.md` for the full design:
- **Up:** local sales/purchases → cloud `offline/sync_ops` (idempotent via `client_uuid`).
- **Down:** master-data via snapshot / optional `/sync/pull`.
- Per-device sync token in `env.desktop` (`CLOUD_SYNC_TOKEN`) + `CLOUD_SYNC_BASE_URL`.

---

## Notes & gotchas
- **Per-user install** (`%LOCALAPPDATA%\Programs\ElitePOS`) so Laravel's `storage/` stays writable (no admin).
- **Live DB** lives in `%APPDATA%\ElitePOS\data` (seeded on first run from the bundle) — uninstall keeps it by default.
- The bundled `php.ini` fixes the broken defaults (`php_gd2`/`php_mysql` don't exist in PHP 8) and enables
  `mbstring`, `fileinfo`, `zip`, etc.
- PHPDesktop serves on `127.0.0.1:8899`; MariaDB on `127.0.0.1:3307` — both loopback-only.
- Installer size ≈ **250–350 MB** (Chromium + PHP + MariaDB + app).
