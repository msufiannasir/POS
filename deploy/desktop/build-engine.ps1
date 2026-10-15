<#
  Elite POS - ENGINE build (built ONCE, reused by every site).

  Assembles the shared, data-less desktop engine: PHPDesktop + portable PHP + portable
  MariaDB + the Laravel app (code + vendor) + Passport oauth keys + launchers, with an
  EMPTY-but-migrated database (schema only, NO company data). Then compiles it once into
  Elite-POS-Engine-Setup.exe. A per-site "data pack" (build-datapack.ps1) later supplies the
  company's seed + .env, so per-site builds take seconds instead of recompressing this ~700MB
  engine every time.

  Output:
    deploy/desktop/build/engine/ElitePOS/           (assembled dist)
    deploy/desktop/build/engine/Elite-POS-Engine-Setup.exe[.done]

  Usage:
    powershell -ExecutionPolicy Bypass -File build-engine.ps1 [-SkipCompile]
#>
param(
  [switch]$SkipCompile
)
# Continue, not Stop: native mariadb/mysqladmin clients write notices to stderr which, under
# Stop, PowerShell turns into fatal errors. Explicit throws + a final guard catch real ones.
$ErrorActionPreference = "Continue"
$App     = "C:\xampp\htdocs\elite"
$Desktop = "$App\deploy\desktop"
$Build   = "$Desktop\build"
$PdSrc   = "$Build\phpdesktop\phpdesktop-chrome-130.1-php-8.3"
$OutDir  = "$Build\engine"
$Dist    = "$OutDir\ElitePOS"
$Php     = "$Dist\php\php.exe"

function Step($m){ Write-Host "`n==== $m ====" -ForegroundColor Cyan }

Step "1/7 Fresh engine dist from PHPDesktop"
# Kill any bundled mysqld from a previous engine build so it isn't holding file locks.
Get-CimInstance Win32_Process -Filter "Name='mysqld.exe'" | Where-Object { $_.CommandLine -like "*\engine\*" } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
Start-Sleep -Seconds 2
if (Test-Path $OutDir) { Remove-Item $OutDir -Recurse -Force }
New-Item -ItemType Directory -Force -Path $Dist | Out-Null
Copy-Item "$PdSrc\*" $Dist -Recurse -Force
Rename-Item "$Dist\phpdesktop-chrome.exe" "ElitePOS.exe" -Force
if (Test-Path "$Dist\www") { Remove-Item "$Dist\www" -Recurse -Force }
Copy-Item "$Desktop\settings.json" "$Dist\settings.json" -Force
Copy-Item "$Desktop\php.ini"       "$Dist\php\php.ini"    -Force

Step "2/7 Copy the Laravel app into www (runtime files ONLY - no docs/source/dumps/keys)"
# INCLUDE list (same as CodeUpdateController::buildPackage): only what runs. Never shipped:
# resources\src (Vue source; the bundle is in public\js), *.md plans, backups, SQL dumps, stray
# .env copies, and ALL of storage\ - it holds the CLOUD's Passport signing keys, the OTA
# publisher-private.key and DB dumps. Each install makes its own Passport keys (launch.bat).
$inclDirs  = @("app","bootstrap","config","database","Modules","public","resources\views","routes","vendor")
$inclFiles = @("artisan","composer.json","server.php","modules_statuses.json","version.txt")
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
$pruned = Get-ChildItem -LiteralPath "\\?\$Dist\www" -File -Recurse -ErrorAction SilentlyContinue | Where-Object { $_.FullName.Length -gt 255 }
foreach ($f in $pruned) { Remove-Item -LiteralPath $f.FullName -Force -ErrorAction SilentlyContinue }
foreach ($bad in @("storage\oauth-private.key","storage\app\code-update","storage\app\license","resources\src")) {
  if (Test-Path "$Dist\www\$bad") { throw "SECURITY: $bad must never be in the bundle" }
}

Step "3/7 Template .env (baked APP_KEY + desktop sync role; data pack overwrites per-site)"
Copy-Item "$Desktop\env.desktop" "$Dist\www\.env" -Force
Remove-Item Env:APP_KEY -ErrorAction SilentlyContinue
Push-Location "$Dist\www"
& $Php artisan key:generate --force | Out-Null
& $Php artisan config:clear | Out-Null
& $Php artisan route:clear  | Out-Null
& $Php artisan view:clear   | Out-Null
Pop-Location
$envPath = "$Dist\www\.env"
$e = Get-Content $envPath -Raw
if ($e -match '(?m)^APP_KEY=\s*$') {
  $kb = New-Object byte[] 32
  [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($kb)
  $e = $e -replace '(?m)^APP_KEY=.*$', ('APP_KEY=base64:' + [Convert]::ToBase64String($kb))
}
if ($e -match '(?m)^SYNC_ROLE=') { $e = $e -replace '(?m)^SYNC_ROLE=.*','SYNC_ROLE=desktop' } else { $e = $e.TrimEnd() + "`r`nSYNC_ROLE=desktop`r`n" }
Set-Content $envPath $e -Encoding ASCII

Step "4/7 Unpack portable MariaDB"
if (-not (Test-Path "$Build\mariadb_x")) { Expand-Archive "$Build\mariadb.zip" "$Build\mariadb_x" -Force }
$mdTop = Get-ChildItem "$Build\mariadb_x" -Directory | Select-Object -First 1
New-Item -ItemType Directory -Force -Path "$Dist\mariadb" | Out-Null
foreach ($sub in @('bin','share','lib')) {
  $src = Join-Path $mdTop.FullName $sub
  if (Test-Path $src) {
    New-Item -ItemType Directory -Force -Path "$Dist\mariadb\$sub" | Out-Null
    Copy-Item "$src\*" "$Dist\mariadb\$sub" -Recurse -Force
  }
}
Copy-Item "$Desktop\my.ini" "$Dist\mariadb\my.ini" -Force
if (-not (Test-Path "$Dist\mariadb\bin\mariadb.exe")) { throw "MariaDB client missing after copy - bin layout wrong" }

Step "5/7 Empty but MIGRATED data-seed (schema only; the data pack imports company data)"
$seedDir  = "$Dist\mariadb\data-seed"
$plugin   = "$Dist\mariadb\lib\plugin"
$seedPort = 3308
$mysql    = "$Dist\mariadb\bin\mariadb.exe"
if (Test-Path $seedDir) { Remove-Item $seedDir -Recurse -Force }
& "$Dist\mariadb\bin\mariadb-install-db.exe" --datadir="$seedDir" 2>&1 | Out-Null
$mysqldArgs = @("--no-defaults", "--basedir=$Dist\mariadb", "--datadir=$seedDir", "--port=$seedPort", "--bind-address=127.0.0.1", "--skip-grant-tables", "--max-allowed-packet=512M", "--sql-mode=NO_ENGINE_SUBSTITUTION")
$proc = Start-Process "$Dist\mariadb\bin\mysqld.exe" -ArgumentList $mysqldArgs -PassThru -WindowStyle Hidden
$cli = @("--no-defaults", "--plugin-dir=$plugin", "-h", "127.0.0.1", "-P", "$seedPort", "-u", "root", "--max-allowed-packet=512M")
Start-Sleep -Seconds 3
$ready = $false
for ($i = 0; $i -lt 40; $i++) {
  & "$Dist\mariadb\bin\mysqladmin.exe" --no-defaults --plugin-dir="$plugin" -h 127.0.0.1 -P $seedPort -u root ping 2>$null | Out-Null
  if ($LASTEXITCODE -eq 0) { $ready = $true; break }
  Start-Sleep -Seconds 2
}
if (-not $ready) { throw "bundled MariaDB did not become ready on port $seedPort within ~80s" }
& $mysql @cli -e "CREATE DATABASE IF NOT EXISTS elite_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
# Force the schema migrate against the seed DB (immutable Dotenv would otherwise honour any
# inherited DB_* env from a parent process — the same trap build-site.ps1 documents).
(Get-Content $envPath) -replace '^DB_PORT=.*',"DB_PORT=$seedPort" | Set-Content $envPath -Encoding ASCII
$env:DB_CONNECTION='mysql'; $env:DB_HOST='127.0.0.1'; $env:DB_PORT="$seedPort"; $env:DB_DATABASE='elite_pos'; $env:DB_USERNAME='root'; $env:DB_PASSWORD=''
Push-Location "$Dist\www"
& $Php artisan config:clear 2>&1 | Out-Null
& $Php artisan migrate --force 2>&1 | Select-Object -Last 1
Pop-Location
Remove-Item Env:DB_CONNECTION, Env:DB_HOST, Env:DB_PORT, Env:DB_DATABASE, Env:DB_USERNAME, Env:DB_PASSWORD -ErrorAction SilentlyContinue
$tbls = (& $mysql @cli elite_pos -N -s -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='elite_pos';" 2>$null | Select-Object -First 1)
if (-not ("$tbls".Trim() -match '^[1-9]')) { throw "Engine schema migrate failed: no tables in elite_pos" }
Write-Host "engine schema ready: $tbls tables (no company data)"
(Get-Content $envPath) -replace '^DB_PORT=.*','DB_PORT=3309' | Set-Content $envPath -Encoding ASCII
& "$Dist\mariadb\bin\mysqladmin.exe" @cli shutdown 2>&1 | Out-Null
Start-Sleep -Seconds 3
if (-not $proc.HasExited) { Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue }

Step "6/7 Launchers"
Copy-Item "$Desktop\launch.bat" "$Dist\launch.bat" -Force
Copy-Item "$Desktop\launch.vbs" "$Dist\launch.vbs" -Force
if (Test-Path "$Desktop\Switch-Site.bat") { Copy-Item "$Desktop\Switch-Site.bat" "$Dist\Switch-Site.bat" -Force }

if ($SkipCompile) {
  Step "7/7 SKIPPED compile (-SkipCompile). Engine dist ready at: $Dist"
  return
}
Step "7/7 Compile engine installer with Inno Setup (solid lzma2, ~14 min, once)"
$iscc = "$env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe"
$outBase = "Elite-POS-Engine-Setup"
$isccArgs = @("/dSourceDir=$Dist", "/dOutputDir=$OutDir", "/dOutputBaseFilename=$outBase", "/dAppName=Elite POS", "installer.iss")
Push-Location $Desktop
& $iscc @isccArgs 2>&1 | Select-Object -Last 5
Pop-Location
$exe = "$OutDir\$outBase.exe"
if (Test-Path $exe) {
  $bytes = (Get-Item $exe).Length
  if ($bytes -lt 80MB) { throw ("Engine installer truncated ({0:N0} MB) - compile interrupted" -f ($bytes/1MB)) }
  Set-Content -Path "$exe.done" -Value $bytes -Encoding ASCII
  Write-Host ("DONE -> {0} ({1:N0} MB)" -f $exe, ($bytes/1MB)) -ForegroundColor Green
}
else { throw "Engine installer not produced" }
