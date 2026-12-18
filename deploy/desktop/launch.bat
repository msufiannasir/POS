@echo off
REM ============================================================================
REM Elite POS — desktop launcher
REM 1) first run: seed the local DB from the bundled template into %APPDATA%
REM 2) start bundled MariaDB (loopback-only, single-user => --skip-grant-tables)
REM 3) open the app window; when closed, shut MariaDB down
REM ============================================================================
setlocal
set "BASE=%~dp0"
set "MARIADB=%BASE%mariadb"
set "APPDIR=%APPDATA%\ElitePOS"
set "DATADIR=%APPDIR%\data"
set "DBPORT=3309"

REM --- kill any orphaned bundled mysqld from a previous unclean exit (never XAMPP's) ---
powershell -NoProfile -Command "Get-CimInstance Win32_Process -Filter \"Name='mysqld.exe'\" | Where-Object { $_.ExecutablePath -like '*ElitePOS*mariadb*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }" >nul 2>&1

REM --- OPcache FILE cache (BIG speedup) -----------------------------------------------------
REM The bundled PHP serves pages as CGI (php-cgi spawned per request), so the in-memory opcode
REM cache is cold every request and recompiles the whole app each load. Point php.ini at a
REM per-install writable file cache so compiled opcodes PERSIST across requests, and enable
REM file_cache_only (which also sidesteps the Windows SHM "ASLR" fatal). Done here — before any
REM php call below — and idempotent, so the baked placeholder becomes a path valid on THIS PC.
set "OPCDIR=%APPDIR%\opcache"
if not exist "%APPDIR%" mkdir "%APPDIR%" >nul 2>&1
if not exist "%OPCDIR%" mkdir "%OPCDIR%" >nul 2>&1
powershell -NoProfile -Command "$p='%BASE%php\php.ini'; if(Test-Path $p){ $d=('%OPCDIR%' -replace '\\','/'); $c=Get-Content $p -Raw; $c=$c -replace '(?m)^opcache\.file_cache\s*=.*', ('opcache.file_cache = \"'+$d+'\"'); $c=$c -replace '(?m)^opcache\.file_cache_only\s*=.*','opcache.file_cache_only = 1'; Set-Content $p $c -Encoding ASCII -NoNewline }" >nul 2>&1

REM ============================================================================
REM SELF-HEAL: never open the app with a missing document root. If a PREVIOUS code-update
REM swap was interrupted (power loss, a cross-volume move that failed, an AV lock) www can be
REM gone while the prior tree survives as www.bak. Restoring it here guarantees Mongoose always
REM has a www\public to serve — so the "Not Found" dead-end can never persist across launches.
REM ============================================================================
if not exist "%BASE%www\public\index.php" if exist "%BASE%www.bak\public\index.php" (
  echo Repairing application files . . .
  if exist "%BASE%www" rmdir /S /Q "%BASE%www"
  ren "%BASE%www.bak" "www"
)

REM ============================================================================
REM CODE UPDATE APPLY (code swap + forward migrations; old www RETAINED as www.bak).
REM Runs BEFORE the app window opens so the live www is never swapped mid-request.
REM code:update staged a COMPLETE www tree + update.flag; here we carry the install-specific
REM dirs into it (so it's runnable), stage the result ON THE INSTALL VOLUME, VERIFY it, then
REM swap by same-volume rename with rollback. The old `ren`+`move` pair had no verify and no
REM rollback: if `move` failed (notably a directory move across drives, e.g. OneDrive/profile-
REM redirected %APPDATA%) www was left MISSING and the flag was cleared, so every later launch
REM served Mongoose "Not Found" forever. This version can only ever leave a WORKING www behind.
REM Pending DB migrations run below once MariaDB is up (forward-only; journal-rollback is M2).
REM ============================================================================
set "STG=%APPDIR%\update-staging"
if not exist "%STG%\update.flag" goto :update_done
if not exist "%STG%\www\artisan" goto :update_done
echo Applying code update . . . please wait, do not close.
REM carry install-specific dirs into the staged tree (excluded from the package)
if exist "%BASE%www\.env" copy /Y "%BASE%www\.env" "%STG%\www\.env" >nul
robocopy "%BASE%www\storage" "%STG%\www\storage" /E /NFL /NDL /NJH /NJS /NP >nul
robocopy "%BASE%www\vendor"  "%STG%\www\vendor"  /E /NFL /NDL /NJH /NJS /NP >nul
REM Materialise the new tree ON THE INSTALL VOLUME first. robocopy /MOVE copies-then-deletes, so
REM it works even when update-staging is on a different drive than the install (a bare `move` of a
REM directory silently fails across drives). Fresh www.new each time so a stale partial can't leak.
if exist "%BASE%www.new" rmdir /S /Q "%BASE%www.new"
robocopy "%STG%\www" "%BASE%www.new" /E /MOVE /NFL /NDL /NJH /NJS /NP >nul
REM robocopy exit >=8 is a real copy failure; also require the entrypoint + artisan actually
REM landed. If staging is incomplete, abort WITHOUT touching the live www (keep the flag, retry).
if %ERRORLEVEL% GEQ 8 goto :update_fail
if not exist "%BASE%www.new\public\index.php" goto :update_fail
if not exist "%BASE%www.new\artisan" goto :update_fail
REM Swap on the SAME volume (fast, reliable renames). Old tree kept as www.bak (M1 retention).
if exist "%BASE%www.bak" rmdir /S /Q "%BASE%www.bak"
ren "%BASE%www" "www.bak"
ren "%BASE%www.new" "www"
REM If the final rename somehow didn't take, roll straight back to the retained tree and retry.
if not exist "%BASE%www\public\index.php" (
  if exist "%BASE%www" rmdir /S /Q "%BASE%www"
  if exist "%BASE%www.bak\public\index.php" ren "%BASE%www.bak" "www"
  goto :update_fail
)
REM the package EXCLUDES bootstrap\cache (never ship a stale manifest) so the new tree
REM has none; recreate it and regenerate the discovered-packages manifest, otherwise the
REM framework service providers (view, etc.) never register and every request 500s.
if not exist "%BASE%www\bootstrap\cache" mkdir "%BASE%www\bootstrap\cache"
pushd "%BASE%www" & "%BASE%php\php.exe" artisan package:discover >nul 2>&1 & "%BASE%php\php.exe" artisan config:clear >nul 2>&1 & popd
REM Code changed (OTA): drop the OPcache file cache so the new code can't be shadowed by cached
REM opcodes compiled from the previous version. It rebuilds lazily on the next requests.
if exist "%OPCDIR%" rmdir /S /Q "%OPCDIR%" >nul 2>&1
mkdir "%OPCDIR%" >nul 2>&1
del "%STG%\update.flag" >nul 2>&1
REM An OTA code update may add new tables/columns (e.g. the stock-sync ledger). Mark that the
REM DB needs migrating; it runs below once MariaDB is up — so the shop gets schema changes with
REM NO reinstall. (migrate only runs PENDING migrations, so it is safe/idempotent.)
type nul > "%APPDIR%\needs-migrate.flag"
echo Update applied. Previous version kept at www.bak
goto :update_done

:update_fail
REM The update could not be applied safely this launch. The live www is untouched (or was rolled
REM back), and update.flag is KEPT so the swap is retried next launch instead of being lost. Clear
REM only the partial staging so a half-copied www.new can't be mistaken for the real tree.
if exist "%BASE%www.new" rmdir /S /Q "%BASE%www.new"
echo Update deferred - keeping the current working version; will retry on next launch.

:update_done

REM --- first run: copy the pre-seeded database to a writable location ---
if not exist "%DATADIR%" (
  echo Setting up Elite POS for first use . . .
  if not exist "%APPDIR%" mkdir "%APPDIR%"
  xcopy /E /I /H /Y "%MARIADB%\data-seed" "%DATADIR%" >nul
)

REM --- which launcher started this session (the app only changes the DB password under the current one) ---
> "%APPDIR%\running-launcher.txt" echo %~nx0

REM --- DB password: set from the super-admin panel; the app keeps it in %APPDIR%\db.secret.
REM No file = no password = --skip-grant-tables (loopback-only), exactly as before. ---
set "DBPASS="
if exist "%APPDIR%\db.secret" set /p DBPASS=<"%APPDIR%\db.secret"
set "GRANTS=--skip-grant-tables"
set "PWARG="
if defined DBPASS (
  set "GRANTS="
  set "PWARG=-p%DBPASS%"
)

REM --- start the bundled database (loopback only) ---
start "" /B "%MARIADB%\bin\mysqld.exe" --no-defaults --basedir="%MARIADB%" --datadir="%DATADIR%" --port=%DBPORT% --bind-address=127.0.0.1 %GRANTS% --sql-mode=NO_ENGINE_SUBSTITUTION --max-allowed-packet=256M

REM --- wait until MariaDB accepts connections (max ~20s) ---
set /a tries=0
:waitdb
REM (ping exits 0 whenever the server is up, even if the password is refused)
"%MARIADB%\bin\mysqladmin.exe" --no-defaults --plugin-dir="%MARIADB%\lib\plugin" -h 127.0.0.1 -P %DBPORT% -u root %PWARG% ping >nul 2>&1
if %errorlevel%==0 goto dbok
set /a tries+=1
if %tries% gtr 40 goto dbok
ping -n 2 127.0.0.1 >nul
goto waitdb
:dbok

REM --- a freshly seeded data folder has no password yet: give it the one in db.secret ---
if defined DBPASS (
  "%MARIADB%\bin\mariadb.exe" --no-defaults --plugin-dir="%MARIADB%\lib\plugin" -h 127.0.0.1 -P %DBPORT% -u root %PWARG% -e "SELECT 1" >nul 2>&1
  if errorlevel 1 "%MARIADB%\bin\mariadb.exe" --no-defaults --plugin-dir="%MARIADB%\lib\plugin" -h 127.0.0.1 -P %DBPORT% -u root -e "ALTER USER IF EXISTS 'root'@'localhost' IDENTIFIED BY '%DBPASS%'; ALTER USER IF EXISTS 'root'@'127.0.0.1' IDENTIFIED BY '%DBPASS%'; ALTER USER IF EXISTS 'root'@'::1' IDENTIFIED BY '%DBPASS%';" >nul 2>&1
)

REM --- apply pending DB migrations after an OTA code update (flag set by the apply block above).
REM Runs now that MariaDB is up. migrate only runs PENDING migrations (tracked in the migrations
REM table) so it is idempotent and never touches existing data — it just adds new tables/columns
REM a newer code version needs (e.g. stock_movements for two-way stock sync). No reinstall needed.
if exist "%APPDIR%\needs-migrate.flag" (
  echo Updating database . . . please wait.
  pushd "%BASE%www" & "%BASE%php\php.exe" artisan migrate --force >nul 2>&1 & popd
  del "%APPDIR%\needs-migrate.flag" >nul 2>&1
)

REM --- apply a DATA PACK on FIRST install ONLY (never wipe a shop that's already selling) ---
REM A data pack drops its seed + .env under datapack\ and raises reseed.flag. We ALWAYS refresh
REM the sync credentials (.env is safe to overwrite), but we only IMPORT the data snapshot into
REM a brand-new, never-seeded database. Re-importing over a shop that already has local sales
REM would DELETE those sales and reset stock back to the snapshot (real data loss) — so once the
REM DB has been seeded we NEVER re-import. New products/prices from the cloud arrive
REM non-destructively via sync:pull instead. The .seeded marker records "already set up".
if exist "%BASE%datapack\reseed.flag" (
  if exist "%BASE%datapack\.env" copy /Y "%BASE%datapack\.env" "%BASE%www\.env" >nul
  if exist "%APPDIR%\.seeded" (
    echo Keeping your existing local data ^(already set up^).
    del "%BASE%datapack\reseed.flag" >nul 2>&1
  ) else (
    echo Setting up this site's data for first use . . .
    "%MARIADB%\bin\mariadb.exe" --no-defaults --plugin-dir="%MARIADB%\lib\plugin" -h 127.0.0.1 -P %DBPORT% -u root %PWARG% --max-allowed-packet=512M elite_pos < "%BASE%datapack\data-seed.sql"
    if errorlevel 1 (
      echo WARNING: data import reported an error - will retry on next launch.
    ) else (
      REM Offset this device's ids into a high range so a product/client/supplier/category/
      REM brand/unit CREATED on this desktop never collides with a cloud-assigned id (the cloud
      REM uses low ids). Desktop→cloud sync reconciles these by code/name; this keeps the two id
      REM spaces apart so a round-tripped row updates in place instead of duplicating.
      "%MARIADB%\bin\mariadb.exe" --no-defaults --plugin-dir="%MARIADB%\lib\plugin" -h 127.0.0.1 -P %DBPORT% -u root %PWARG% -e "ALTER TABLE elite_pos.products AUTO_INCREMENT=2000000000; ALTER TABLE elite_pos.clients AUTO_INCREMENT=2000000000; ALTER TABLE elite_pos.providers AUTO_INCREMENT=2000000000; ALTER TABLE elite_pos.categories AUTO_INCREMENT=2000000000; ALTER TABLE elite_pos.brands AUTO_INCREMENT=2000000000; ALTER TABLE elite_pos.units AUTO_INCREMENT=2000000000;" >nul 2>&1
      type nul > "%APPDIR%\.seeded"
      del "%BASE%datapack\reseed.flag" >nul 2>&1
    )
  )
  pushd "%BASE%www" & "%BASE%php\php.exe" artisan config:clear >nul 2>&1 & popd
)

REM --- cloud sync: drain any backlog queued in a previous session BEFORE the window
REM opens (quietly exits if offline or if this isn't a desktop install). While the app
REM is open, the in-app sync widget keeps pushing on a timer, so no lingering daemon. ---
pushd "%BASE%www"
REM Each install gets its OWN Passport signing keys (installers no longer ship the server's).
if not exist "%BASE%www\storage\oauth-private.key" "%BASE%php\php.exe" artisan passport:keys --force >nul 2>&1
REM Drain any sales spooled to disk while the DB was down (durability net) INTO the local DB
REM first, so they exist locally before we push to the cloud. Idempotent (dedup on client_uuid).
"%BASE%php\php.exe" artisan offline:replay >nul 2>&1
REM Verify the cloud-sync token belongs to THIS site before pushing. A crossed/stranded token
REM (another site's token left by a reinstall) is logged here and makes sync:push halt safely
REM (backlog preserved) instead of failing every sale. The in-app badge also shows "Setup needed".
"%BASE%php\php.exe" artisan sync:verify-token >> "%APPDATA%\ElitePOS\sync-token.log" 2>&1
REM Refresh the per-device license state from the cloud (picks up a super-admin block/unblock and
REM whether licensing is required). Writes license.json; the in-app gate reflects it immediately.
REM Never locks on a connection failure — an offline device keeps its last-known state.
"%BASE%php\php.exe" artisan license:check >nul 2>&1
"%BASE%php\php.exe" artisan sync:push >nul 2>&1
"%BASE%php\php.exe" artisan sync:pull >nul 2>&1
popd

REM --- open the app (blocks until the window is closed) ---
"%BASE%ElitePOS.exe"

REM --- CRITICAL: do NOT shut the DB down if another ElitePOS instance is still running. ---
REM settings.json has single_instance=true, so a SECOND click of the shortcut makes the new
REM ElitePOS.exe hand off to the already-open window and exit IMMEDIATELY — which returns from the
REM line above at once and would fall straight into the shutdown below, killing the DB out from
REM under the instance that's still open (the app then goes "Offline" with a stripped navbar, or
REM 500s). Give any child windows of a genuine close a moment to exit, then only shut the shared
REM bundled DB down when NO ElitePOS.exe remains (the real last-close).
ping -n 3 127.0.0.1 >nul
tasklist /FI "IMAGENAME eq ElitePOS.exe" 2>nul | find /I "ElitePOS.exe" >nul && goto :keep_db_up

REM --- genuine last close: shut the database down cleanly (re-read the password: it may have been
REM set or removed from the super-admin panel while the app was open) ---
set "DBPASS="
if exist "%APPDIR%\db.secret" set /p DBPASS=<"%APPDIR%\db.secret"
set "PWARG="
if defined DBPASS set "PWARG=-p%DBPASS%"
"%MARIADB%\bin\mysqladmin.exe" --no-defaults --plugin-dir="%MARIADB%\lib\plugin" -h 127.0.0.1 -P %DBPORT% -u root %PWARG% shutdown >nul 2>&1

:keep_db_up
endlocal
