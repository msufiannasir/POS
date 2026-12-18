<#
  Elite POS - PER-SITE desktop build.
  Assembles an installer pre-loaded with ONE company's data so its admin logs in OFFLINE
  immediately. Reuses the shared engine (PHPDesktop + app + bundled MariaDB); only the
  seeded DATA and the .env (sync role + per-site token) differ per site.

  The caller supplies the data seed (from: php artisan site:export <id>) and the sync token.

  Usage:
    powershell -ExecutionPolicy Bypass -File build-site.ps1 -CompanyId 1 -Slug elitehardware -Token <tok> -SeedFile C:\path\site-1.sql [-CloudUrl https://...] [-SkipCompile]
#>
param(
  [Parameter(Mandatory=$true)][int]$CompanyId,
  [Parameter(Mandatory=$true)][string]$Slug,
  [Parameter(Mandatory=$true)][string]$Token,
  [Parameter(Mandatory=$true)][string]$SeedFile,
  [string]$CloudUrl = "https://techsolspos.techsolsint.com",
  [int]$DbPort = 0,
  [int]$WebPort = 0,
  [int]$RequireKey = 0,
  [switch]$SkipCompile
)
# Continue (not Stop): native DB clients (mariadb/mysqladmin) write notices to stderr
# which, under Stop, PowerShell turns into fatal errors. Explicit `throw`s + a final
# verification guard real failures instead.
$ErrorActionPreference = "Continue"
$App     = "C:\xampp\htdocs\elite"
$Desktop = "$App\deploy\desktop"
$Build   = "$Desktop\build"
$PdSrc   = "$Build\phpdesktop\phpdesktop-chrome-130.1-php-8.3"
# dist-FULL (not dist-site, which build-datapack.ps1 owns) so the monolithic single-file
# installer never clashes with a data pack build for the same company.
$OutDir  = "$Build\dist-full-$CompanyId"
$Dist    = "$OutDir\ElitePOS"
$Php     = "$Dist\php\php.exe"
# Per-site install + data folder so several single-site apps (trader, trader2, …) coexist
# independently on one PC: each installs to Programs\ElitePOS-<slug> and keeps its data in
# %APPDATA%\ElitePOS-<slug>. Slug is sanitised to a safe folder name.
$SlugSafe       = ($Slug -replace '[^A-Za-z0-9\-_]','-')
$InstallDirName = "ElitePOS-$SlugSafe"
# UNIQUE DB port per site so several single-site apps run on one PC without colliding — each
# app's MariaDB + web app talk on their OWN port, so every site always reaches its OWN database.
# The port is ALLOCATED by PortAllocator (passed in via -DbPort, freed/reused as sites come and
# go). Fallback to a company-id-derived port if the caller didn't pass one (e.g. a manual build).
if ($DbPort -le 0) { $DbPort = 33000 + $CompanyId }
# UNIQUE web-server port per site too (PHPDesktop's bundled server). Previously hard-coded 8899
# for EVERY site, so two single-site apps on one PC fought over 0.0.0.0:8899 and the 2nd failed
# to start. Derive it from the (already unique) DB port so it needs no separate pool and stays
# stable per site: DB 33000-33999 -> web 8800-9799. Baked into settings.json + .env + the
# firewall rule below. Clamp to a sane range if a caller passed an odd DbPort.
if ($WebPort -le 0) { $WebPort = 8800 + ($DbPort - 33000) }
if ($WebPort -lt 1024 -or $WebPort -gt 65535) { $WebPort = 8800 + ($CompanyId % 1000) }

function Step($m){ Write-Host "`n==== $m ====" -ForegroundColor Cyan }

if (-not (Test-Path $SeedFile)) { throw "Seed file not found: $SeedFile" }

Step "1/7 Fresh dist from PHPDesktop (company $CompanyId / $Slug)"
# Kill any bundled mysqld from a previous build of THIS site so it isn't holding file
# locks (which would leave a partial dist and make the MariaDB copy nest into bin\bin).
Get-CimInstance Win32_Process -Filter "Name='mysqld.exe'" | Where-Object { $_.CommandLine -like "*dist-full-$CompanyId*" } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
Start-Sleep -Seconds 2
if (Test-Path $OutDir) { Remove-Item $OutDir -Recurse -Force }
New-Item -ItemType Directory -Force -Path $Dist | Out-Null
Copy-Item "$PdSrc\*" $Dist -Recurse -Force
Rename-Item "$Dist\phpdesktop-chrome.exe" "ElitePOS.exe" -Force
if (Test-Path "$Dist\www") { Remove-Item "$Dist\www" -Recurse -Force }
Copy-Item "$Desktop\settings.json" "$Dist\settings.json" -Force
# Bake THIS site's unique web-server port into settings.json so PHPDesktop binds its own port
# (several single-site apps can then run on one PC). Literal replace of the template's 8899.
# Bind LOOPBACK (127.0.0.1), NOT 0.0.0.0: a 0.0.0.0 bind is network-facing, so Windows Firewall
# gates it and PHPDesktop dies with "internal local server was blocked by your firewall" whenever
# the install-time UAC firewall prompt is declined (or the PC is on a Public network). Loopback is
# never firewalled, so the POS always starts. (LAN phone-scanner needs 0.0.0.0 + the firewall rule
# — that path is optional/untested and phones also work via cloud relay.)
$sj = Get-Content "$Dist\settings.json" -Raw
$sj = $sj.Replace('["127.0.0.1", 8899]', '["127.0.0.1", ' + $WebPort + ']')
# ASCII (not UTF8) — PowerShell 5.1's UTF8 writes a BOM, which PHPDesktop's JSON parser chokes
# on. settings.json is ASCII-only, so ASCII is safe and BOM-free (matches the .env writes).
Set-Content "$Dist\settings.json" $sj -Encoding ASCII
Copy-Item "$Desktop\php.ini"       "$Dist\php\php.ini"    -Force

Step "2/7 Copy the Laravel app into www (runtime files ONLY - no docs/source/dumps/keys)"
# INCLUDE list (same as CodeUpdateController::buildPackage): only what runs. Never shipped:
# resources\src (Vue source; the bundle is in public\js), *.md plans, backups, SQL dumps, stray
# .env copies, and ALL of storage\ - it holds the CLOUD's Passport signing keys, the OTA
# publisher-private.key and DB dumps. Each install makes its own Passport keys (launch.bat).
$inclDirs  = @("app","bootstrap","config","database","Modules","public","resources\views","routes","vendor")
$inclFiles = @("artisan","composer.json","server.php","modules_statuses.json","version.txt","cacert.pem")
$junkXF    = @(".env",".env.*","*.log","*.bak*","*.orig","*.md","*.sql","*.stackdump","yarn.lock")
foreach ($d in $inclDirs) {
  if (-not (Test-Path "$App\$d")) { continue }
  robocopy "$App\$d" "$Dist\www\$d" /E /NFL /NDL /NJH /NJS /XD "$App\bootstrap\cache" /XF @junkXF | Out-Null
  if ($LASTEXITCODE -ge 8) { throw "robocopy $d failed ($LASTEXITCODE)" }
}
foreach ($f in $inclFiles) { if (Test-Path "$App\$f") { Copy-Item "$App\$f" "$Dist\www\$f" -Force } }
# launcher template, rendered by App\Support\DesktopLauncher (OTA cannot replace launch.bat itself)
New-Item -ItemType Directory -Force -Path "$Dist\www\deploy\desktop" | Out-Null
foreach ($f in @("launch.bat","launch.vbs")) { Copy-Item "$Desktop\$f" "$Dist\www\deploy\desktop\$f" -Force }
foreach ($d in @("storage\app\public","storage\logs","storage\framework\cache\data","storage\framework\sessions","storage\framework\views","bootstrap\cache")) {
  New-Item -ItemType Directory -Force -Path "$Dist\www\$d" | Out-Null
}
# The app is "installed" ONLY if storage/app/public/installed exists (routes/web.php gates EVERY
# page on it; SetupController writes it as the last wizard step). We ship a PRE-SEEDED DB, but the
# whole storage\ tree is excluded above (it holds cloud secrets) and recreated empty — which drops
# this marker, so the desktop app wrongly showed the "Stocky Setup" wizard and, on finish, re-ran
# the seeders against the already-seeded DB => "1062 Duplicate entry '1' for key 'PRIMARY'". Recreate
# the marker here so a pre-seeded install goes straight to login and NEVER runs the installer.
Set-Content -Path "$Dist\www\storage\app\public\installed" -Value "Contents" -NoNewline -Encoding ASCII
$pruned = Get-ChildItem -LiteralPath "\\?\$Dist\www" -File -Recurse -ErrorAction SilentlyContinue | Where-Object { $_.FullName.Length -gt 255 }
foreach ($f in $pruned) { Remove-Item -LiteralPath $f.FullName -Force -ErrorAction SilentlyContinue }
# Pruning long paths (>255) is a guard so robocopy/Inno/the target FS don't choke — but if a
# NEEDED file is ever that deep it would vanish silently. Surface exactly what was dropped so a
# runtime "class not found" after an install can be traced here instead of being a mystery.
if ($pruned.Count -gt 0) {
  Write-Warning ("Pruned {0} over-long (>255 char) path(s) from the bundle:" -f $pruned.Count)
  foreach ($f in $pruned) { Write-Warning ("  dropped: " + $f.FullName.Replace("\\?\$Dist\www\", "www\")) }
}
foreach ($bad in @("storage\oauth-private.key","storage\app\code-update","storage\app\license","resources\src")) {
  if (Test-Path "$Dist\www\$bad") { throw "SECURITY: $bad must never be in the bundle" }
}

Step "3/7 Per-site .env (APP_KEY + desktop sync role + this site token)"
Copy-Item "$Desktop\env.desktop" "$Dist\www\.env" -Force
# Unset any inherited APP_KEY (this script may be launched by site:installer, a subprocess
# that inherits the CLOUD app's APP_KEY) so key:generate correctly writes a fresh key into
# the bundled .env instead of thinking one already exists.
Remove-Item Env:APP_KEY -ErrorAction SilentlyContinue
Push-Location "$Dist\www"
& $Php artisan key:generate --force | Out-Null
& $Php artisan config:clear | Out-Null
Pop-Location
$envPath = "$Dist\www\.env"
$e = Get-Content $envPath -Raw
# Guarantee a valid APP_KEY even if key:generate was a no-op (empty line = missing key).
if ($e -match '(?m)^APP_KEY=\s*$') {
  $kb = New-Object byte[] 32
  [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($kb)
  $e = $e -replace '(?m)^APP_KEY=.*$', ('APP_KEY=base64:' + [Convert]::ToBase64String($kb))
}
if ($e -match '(?m)^SYNC_ROLE=') { $e = $e -replace '(?m)^SYNC_ROLE=.*','SYNC_ROLE=desktop' } else { $e = $e.TrimEnd() + "`r`nSYNC_ROLE=desktop`r`n" }
# ADD-if-missing (not just replace): a plain -replace is a no-op when the line is
# absent from the template .env, which shipped installs with an EMPTY base_url →
# permanent false "Offline" + no sync. Append the line when it isn't already there.
if ($e -match '(?m)^CLOUD_SYNC_BASE_URL=') { $e = $e -replace '(?m)^CLOUD_SYNC_BASE_URL=.*', ('CLOUD_SYNC_BASE_URL=' + $CloudUrl) } else { $e = $e.TrimEnd() + "`r`nCLOUD_SYNC_BASE_URL=$CloudUrl`r`n" }
if ($e -match '(?m)^CLOUD_SYNC_TOKEN=')    { $e = $e -replace '(?m)^CLOUD_SYNC_TOKEN=.*',    ('CLOUD_SYNC_TOKEN=' + $Token) }    else { $e = $e.TrimEnd() + "`r`nCLOUD_SYNC_TOKEN=$Token`r`n" }
# Match APP_URL to THIS site's web port (used for Laravel URL generation / asset links).
$e = $e -replace '(?m)^APP_URL=.*', ('APP_URL=http://127.0.0.1:' + $WebPort)
# FORCE the bundled-DB coordinates to their known-correct values. The seed is ALWAYS imported into
# the `elite_pos` database on loopback with no password (skip-grant-tables), so the shipped .env must
# point there. Forcing them (instead of trusting the template) guards against a drifted/edited .env
# shipping a wrong DB name/password — which would make the app connect to a non-existent database.
$e = $e -replace '(?m)^DB_HOST=.*',     'DB_HOST=127.0.0.1'
$e = $e -replace '(?m)^DB_DATABASE=.*', 'DB_DATABASE=elite_pos'
$e = $e -replace '(?m)^DB_USERNAME=.*', 'DB_USERNAME=root'
$e = $e -replace '(?m)^DB_PASSWORD=.*', 'DB_PASSWORD='
Set-Content $envPath $e -Encoding ASCII

Step "4/7 Unpack portable MariaDB"
if (-not (Test-Path "$Build\mariadb_x")) { Expand-Archive "$Build\mariadb.zip" "$Build\mariadb_x" -Force }
$mdTop = Get-ChildItem "$Build\mariadb_x" -Directory | Select-Object -First 1
New-Item -ItemType Directory -Force -Path "$Dist\mariadb" | Out-Null
# Copy the CONTENTS of each subfolder (not the folder itself) so an existing target dir
# never causes nesting (bin\bin). Guard the destination is empty first.
foreach ($sub in @('bin','share','lib')) {
  $src = Join-Path $mdTop.FullName $sub
  if (Test-Path $src) {
    New-Item -ItemType Directory -Force -Path "$Dist\mariadb\$sub" | Out-Null
    Copy-Item "$src\*" "$Dist\mariadb\$sub" -Recurse -Force
  }
}
Copy-Item "$Desktop\my.ini" "$Dist\mariadb\my.ini" -Force
if (-not (Test-Path "$Dist\mariadb\bin\mariadb.exe")) { throw "MariaDB client missing after copy - bin layout wrong" }

Step "5/7 Seed local DB - migrate schema then import site data"
$seedDir  = "$Dist\mariadb\data-seed"
$plugin   = "$Dist\mariadb\lib\plugin"
# UNIQUE temporary seed port per company so two builds running concurrently never collide on a
# shared port (which previously aborted a build with "0 rows imported"). This is a build-time
# port only (torn down when seeding finishes); distinct from the app's runtime port (33000+).
$seedPort = 3700 + $CompanyId
$mysql    = "$Dist\mariadb\bin\mariadb.exe"
if (Test-Path $seedDir) { Remove-Item $seedDir -Recurse -Force }
& "$Dist\mariadb\bin\mariadb-install-db.exe" --datadir="$seedDir" 2>&1 | Out-Null
# sql-mode matches the cloud (NO_ENGINE_SUBSTITUTION, non-strict) so data that the cloud
# accepted imports verbatim; max-allowed-packet is generous for large multi-row INSERTs.
$mysqldArgs = @("--no-defaults", "--basedir=$Dist\mariadb", "--datadir=$seedDir", "--port=$seedPort", "--bind-address=127.0.0.1", "--skip-grant-tables", "--max-allowed-packet=512M", "--sql-mode=NO_ENGINE_SUBSTITUTION")
$proc = Start-Process "$Dist\mariadb\bin\mysqld.exe" -ArgumentList $mysqldArgs -PassThru -WindowStyle Hidden
$cli = @("--no-defaults", "--plugin-dir=$plugin", "-h", "127.0.0.1", "-P", "$seedPort", "-u", "root", "--max-allowed-packet=512M")
# Wait for the DB to actually ACCEPT connections (a fixed sleep is unreliable under CPU
# load — a half-ready server makes `migrate` skip tables and the import then fails).
Start-Sleep -Seconds 3
$ready = $false
for ($i = 0; $i -lt 40; $i++) {
  & "$Dist\mariadb\bin\mysqladmin.exe" --no-defaults --plugin-dir="$plugin" -h 127.0.0.1 -P $seedPort -u root ping 2>$null | Out-Null
  if ($LASTEXITCODE -eq 0) { $ready = $true; break }
  Start-Sleep -Seconds 2
}
if (-not $ready) { throw "bundled MariaDB did not become ready on port $seedPort within ~80s" }
& $mysql @cli -e "CREATE DATABASE IF NOT EXISTS elite_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
(Get-Content $envPath) -replace '^DB_PORT=.*',"DB_PORT=$seedPort" | Set-Content $envPath -Encoding ASCII
# CRITICAL: when this script is launched by `site:installer` (a Symfony Process), it
# INHERITS the parent artisan's DB_* env (the live cloud DB). Laravel's Dotenv is
# immutable, so those inherited vars would override the dist .env and make `migrate` run
# against the CLOUD instead of the bundled seed DB. Force the seed DB explicitly here.
$env:DB_CONNECTION = 'mysql'
$env:DB_HOST       = '127.0.0.1'
$env:DB_PORT       = "$seedPort"
$env:DB_DATABASE   = 'elite_pos'
$env:DB_USERNAME   = 'root'
$env:DB_PASSWORD   = ''
Push-Location "$Dist\www"
& $Php artisan config:clear 2>&1 | Out-Null
& $Php artisan migrate --force 2>&1 | Select-Object -Last 1
Pop-Location
# Clear the forced DB env so nothing downstream is affected.
Remove-Item Env:DB_CONNECTION, Env:DB_HOST, Env:DB_PORT, Env:DB_DATABASE, Env:DB_USERNAME, Env:DB_PASSWORD -ErrorAction SilentlyContinue
$seedFwd = ($SeedFile -replace '\\','/')
& $mysql @cli elite_pos -e "source $seedFwd;"
# VERIFY the import against the export manifest: every table's row count must match, or a
# dropped INSERT (e.g. oversized chunk) would silently ship an incomplete install.
$countsFile = "$SeedFile.counts"
if (Test-Path $countsFile) {
  $bad = @()
  foreach ($line in (Get-Content $countsFile)) {
    if ($line -match '^(.+)=(\d+)$') {
      $t = $matches[1]; $expected = [int]$matches[2]
      $got = (& $mysql @cli elite_pos -N -s -e "SELECT COUNT(*) FROM $t;" 2>$null | Select-Object -First 1)
      if ([int]("$got".Trim()) -ne $expected) { $bad += "${t}: expected $expected, imported $got" }
    }
  }
  if ($bad.Count -gt 0) { throw ("Import incomplete (manifest mismatch):`n  " + ($bad -join "`n  ")) }
  Write-Host "seed verified: all tables match export manifest"
} else {
  $chk = (& $mysql @cli elite_pos -N -s -e "SELECT COUNT(*) FROM companies;" 2>$null | Select-Object -First 1)
  if (-not ("$chk".Trim() -match '^[1-9]')) { throw "Seed import failed: companies table empty" }
  Write-Host "seeded OK: companies rows = $chk (no manifest)"
}
(Get-Content $envPath) -replace '^DB_PORT=.*',"DB_PORT=$DbPort" | Set-Content $envPath -Encoding ASCII
# Shut the seed DB down CLEANLY, then WAIT for it to fully exit (InnoDB must flush its buffers to
# disk). The old code slept a fixed 3s then force-killed — but flushing a freshly-imported DB often
# takes longer, so the kill left the data-seed dir DIRTY. On the shop's first launch MariaDB then ran
# slow InnoDB crash recovery (seen as "Starting crash recovery ... To recover: N pages"), which could
# exceed launch.bat's DB-ready wait and open the app window before the DB accepted connections — a
# 500 ("No connection could be made") on the start page. Waiting for a clean exit here ships a
# cleanly-closed data dir, so first launch is fast and the DB is up before the window opens.
# NOTE: mysqladmin does NOT accept --max-allowed-packet (it's a query-client/server variable), so
# it must NOT be passed the full $cli (which carries it for the mariadb query client). Passing it
# made mysqladmin abort with "unknown variable 'max-allowed-packet'" BEFORE it ever sent SHUTDOWN —
# the server never stopped, the loop below waited the full 60s, then force-killed it => dirty data
# dir => slow InnoDB crash recovery on first launch. Use mysqladmin-safe args (same as the ping).
$adminCli = @("--no-defaults", "--plugin-dir=$plugin", "-h", "127.0.0.1", "-P", "$seedPort", "-u", "root")
& "$Dist\mariadb\bin\mysqladmin.exe" @adminCli shutdown 2>&1 | Out-Null
for ($i = 0; $i -lt 60; $i++) {
  if ($proc.HasExited) { break }
  Start-Sleep -Seconds 1
}
if (-not $proc.HasExited) {
  Write-Host "  WARNING: seed mysqld did not shut down cleanly within 60s; forcing (data dir may need recovery)"
  Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
} else {
  Write-Host "  seed DB shut down cleanly (data dir is consistent - no crash recovery on first launch)"
}

Step "6/7 Launchers (per-site data folder: %APPDATA%\$InstallDirName)"
# Template launch.bat so THIS site keeps its data in its OWN %APPDATA%\ElitePOS-<slug>
# folder (independent from any other single-site app on the same PC), and so the orphan-
# mysqld cleanup + token log target this install only. Literal .Replace() (not regex).
$lb = Get-Content "$Desktop\launch.bat" -Raw
$lb = $lb.Replace('set "APPDIR=%APPDATA%\ElitePOS"', 'set "APPDIR=%APPDATA%\' + $InstallDirName + '"')
$lb = $lb.Replace('set "DBPORT=3309"', 'set "DBPORT=' + $DbPort + '"')
$lb = $lb.Replace('*ElitePOS*mariadb*', '*' + $InstallDirName + '*mariadb*')
$lb = $lb.Replace('%APPDATA%\ElitePOS\sync-token.log', '%APPDATA%\' + $InstallDirName + '\sync-token.log')
Set-Content "$Dist\launch.bat" $lb -Encoding ASCII
Write-Host "  site DB port = $DbPort (unique per site)"
Write-Host "  site web port = $WebPort (unique per site)"
Copy-Item "$Desktop\launch.vbs" "$Dist\launch.vbs" -Force

Step "6.5/7 Verify the assembled bundle is complete (fail loudly before compiling a broken .exe)"
# A compile can succeed (size-sane) yet the app still fail to START on the customer's PC if a
# critical runtime file is missing (engine exe, php, bundled DB, Laravel entrypoint, vendor
# autoloader, a real APP_KEY, the seeded data dir). Check them here so the gap is caught on the
# BUILD box, not by the shopkeeper. (This is the "no smoke test" gap addressed.)
$required = @(
  "$Dist\ElitePOS.exe", "$Dist\php\php.exe",
  # php-cgi.exe is the binary Mongoose (PHPDesktop's web server) actually runs for EVERY page —
  # php.exe is only the CLI launch.bat uses for artisan. Without php-cgi.exe the DB seeds fine but
  # the browser gets Mongoose's "Not Found" on / (PHP never executes). It is the single file whose
  # absence produces exactly that symptom, so it MUST be verified even though the template ships it.
  "$Dist\php\php-cgi.exe",
  "$Dist\mariadb\bin\mariadb.exe", "$Dist\mariadb\bin\mysqld.exe",
  "$Dist\www\public\index.php", "$Dist\www\vendor\autoload.php",
  "$Dist\www\.env", "$Dist\settings.json", "$Dist\launch.bat", "$Dist\launch.vbs"
)
$missing = $required | Where-Object { -not (Test-Path $_) }
if ($missing.Count -gt 0) { throw ("Bundle incomplete - missing:`n  " + ($missing -join "`n  ")) }
# The web server points cgi_interpreter at php/php-cgi.exe and serves www_directory — if either the
# baked settings.json lost that line or www_directory doesn't resolve to the tree we built, every
# page 404s. Cheap to assert here so a mis-baked settings.json is caught on the build box.
$sjCheck = Get-Content "$Dist\settings.json" -Raw
if ($sjCheck -notmatch 'php/php-cgi\.exe') { throw "settings.json lost its cgi_interpreter (php/php-cgi.exe) - every page would 404" }
if ($sjCheck -notmatch '"www_directory"\s*:\s*"www/public"') { throw "settings.json www_directory is not www/public - Mongoose would not find index.php" }
if (-not (Test-Path "$Dist\mariadb\data-seed")) { throw "Bundle incomplete - seeded DB folder (mariadb\data-seed) missing" }
$envCheck = Get-Content "$Dist\www\.env" -Raw
if ($envCheck -notmatch '(?m)^APP_KEY=base64:.+$') { throw "Bundle .env has no valid APP_KEY - the app would 500 on every request" }
# The pre-seeded app must point at the bundled DB and must be marked installed, or it falls into the
# Stocky setup wizard and re-seeds an already-seeded DB (1062 duplicate-entry). Fail the build here.
if ($envCheck -notmatch '(?m)^DB_DATABASE=elite_pos\s*$') { throw "Bundle .env DB_DATABASE is not elite_pos - the app would connect to the wrong/empty database" }
if (-not (Test-Path "$Dist\www\storage\app\public\installed")) { throw "Bundle missing storage\app\public\installed - the app would show the setup wizard and re-seed (1062 duplicate)" }
Write-Host "bundle verified: engine + php + MariaDB + app + seed + APP_KEY + DB name + installed-marker all present"

if ($SkipCompile) {
  Step "7/7 SKIPPED compile (-SkipCompile). Dist ready at: $Dist"
  return
}
Step "7/7 Compile per-site installer with Inno Setup"
$iscc = "$env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe"
$outBase = "Techsols-POS-$Slug-Setup"
# InstallDirName → DefaultDirName=Programs\ElitePOS-<slug> + per-site registry key + per-site
# data folder (set in launch.bat above) so this single-site app is fully independent.
# Per-site license gate (online verify at install). RequireKey=1 makes the installer demand a
# valid, online-verified key (and bind THIS machine) before it will finish.
$isccArgs = @("/dSourceDir=$Dist", "/dOutputDir=$OutDir", "/dOutputBaseFilename=$outBase", "/dAppName=Techsols POS - $Slug", "/dInstallDirName=$InstallDirName", "/dRequireKey=$RequireKey", "/dCloudUrl=$CloudUrl", "/dSiteToken=$Token", "/dWebPort=$WebPort", "installer.iss")
Push-Location $Desktop
& $iscc @isccArgs 2>&1 | Select-Object -Last 5
Pop-Location
$exe = "$OutDir\$outBase.exe"
if (Test-Path $exe) {
  $bytes = (Get-Item $exe).Length
  # A complete bundle (engine + app + MariaDB) compresses to ~200-270MB. Anything under
  # 80MB means ISCC was killed mid-write and left a truncated .exe — fail loudly so a
  # partial installer is never shipped (this is exactly what stranded site 16 at 51MB).
  if ($bytes -lt 80MB) { throw ("Installer truncated ({0:N0} MB) - compile was interrupted" -f ($bytes/1MB)) }
  # Completion marker, written ONLY after the .exe is fully produced and size-sane. The
  # recovery path (DesktopController) trusts a stranded exe iff this marker exists, so a
  # build that finished-but-wasn't-moved is recovered while a partial one is rejected.
  Set-Content -Path "$exe.done" -Value $bytes -Encoding ASCII
  Write-Host ("DONE -> {0} ({1:N0} MB)" -f $exe, ($bytes/1MB)) -ForegroundColor Green
}
else { throw "Installer not produced" }
