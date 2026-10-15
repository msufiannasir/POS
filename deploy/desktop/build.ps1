<#
  Elite POS — DESKTOP build script
  Assembles PHPDesktop + the Laravel app + bundled MariaDB into deploy\desktop\build\dist\ElitePOS,
  ready for Inno Setup (installer.iss) to package into Elite-POS-Setup.exe.

  Prereqs (one-time, see README.md):
    - deploy\desktop\build\phpdesktop\phpdesktop-chrome-130.1-php-8.3\  (extracted PHPDesktop)
    - deploy\desktop\build\mariadb.zip                                  (downloaded portable MariaDB)

  Usage (from an elevated-not-required PowerShell):
    cd C:\xampp\htdocs\elite\deploy\desktop
    powershell -ExecutionPolicy Bypass -File build.ps1
#>
param(
  [string]$AppSource = "C:\xampp\htdocs\elite"
)
$ErrorActionPreference = "Stop"
$Desktop = "C:\xampp\htdocs\elite\deploy\desktop"
$Build   = "$Desktop\build"
$PdSrc   = "$Build\phpdesktop\phpdesktop-chrome-130.1-php-8.3"
$Dist    = "$Build\dist\ElitePOS"
$Php     = "$Dist\php\php.exe"

function Step($m){ Write-Host "`n==== $m ====" -ForegroundColor Cyan }

# ---------------------------------------------------------------------------
Step "1/7  Fresh dist from PHPDesktop"
if (Test-Path "$Build\dist") { Remove-Item "$Build\dist" -Recurse -Force }
New-Item -ItemType Directory -Force -Path $Dist | Out-Null
Copy-Item "$PdSrc\*" $Dist -Recurse -Force
# rename the launcher, drop PHPDesktop's sample app, install our config
Rename-Item "$Dist\phpdesktop-chrome.exe" "ElitePOS.exe" -Force
if (Test-Path "$Dist\www") { Remove-Item "$Dist\www" -Recurse -Force }
Copy-Item "$Desktop\settings.json" "$Dist\settings.json" -Force
Copy-Item "$Desktop\php.ini"       "$Dist\php\php.ini"    -Force

# ---------------------------------------------------------------------------
Step "2/7  Copy the Laravel app into www\ (excluding dev-only folders)"
# robocopy exit codes 0-7 are success; treat >=8 as failure
$exclDirs  = @("node_modules",".git",".github","tests","deploy","storage\app\desktop","storage\logs","storage\framework\cache","storage\framework\sessions","storage\framework\views")
$roboXD = $exclDirs | ForEach-Object { "$AppSource\$_" }
robocopy $AppSource "$Dist\www" /E /NFL /NDL /NJH /NJS /XD @roboXD /XF ".env" ".env.*" "*.log" | Out-Null
if ($LASTEXITCODE -ge 8) { throw "robocopy failed ($LASTEXITCODE)" }
# ensure writable runtime dirs exist in the bundle
foreach ($d in @("storage\logs","storage\framework\cache\data","storage\framework\sessions","storage\framework\views","bootstrap\cache")) {
  New-Item -ItemType Directory -Force -Path "$Dist\www\$d" | Out-Null
}
# prune files whose full path exceeds Windows MAX_PATH (260) — e.g. junk uploads with
# 200-char names in public\images — Inno Setup can't read them and aborts the build.
$pruned = Get-ChildItem -LiteralPath "\\?\$Dist\www" -File -Recurse -ErrorAction SilentlyContinue |
          Where-Object { $_.FullName.Length -gt 255 }
foreach ($f in $pruned) { Remove-Item -LiteralPath $f.FullName -Force -ErrorAction SilentlyContinue }
if ($pruned) { Write-Host ("   pruned {0} over-long path(s) from www" -f $pruned.Count) }

# ---------------------------------------------------------------------------
Step "3/7  .env + APP_KEY + cached config/routes"
Copy-Item "$Desktop\env.desktop" "$Dist\www\.env" -Force
Remove-Item Env:APP_KEY -ErrorAction SilentlyContinue  # don't let an inherited key suppress key:generate
Push-Location "$Dist\www"
& $Php artisan key:generate --force | Out-Null
& $Php artisan config:clear | Out-Null
& $Php artisan route:clear  | Out-Null
& $Php artisan view:clear   | Out-Null
Pop-Location
# Guarantee a valid APP_KEY even if key:generate was a no-op.
$envFile = "$Dist\www\.env"
$ec = Get-Content $envFile -Raw
if ($ec -match '(?m)^APP_KEY=\s*$') {
  $kb = New-Object byte[] 32
  [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($kb)
  (Get-Content $envFile) -replace '^APP_KEY=.*$', ('APP_KEY=base64:' + [Convert]::ToBase64String($kb)) | Set-Content $envFile -Encoding ASCII
}

# ---------------------------------------------------------------------------
Step "4/7  Unpack portable MariaDB into mariadb\"
if (-not (Test-Path "$Build\mariadb_x")) {
  Expand-Archive "$Build\mariadb.zip" "$Build\mariadb_x" -Force
}
$mdTop = Get-ChildItem "$Build\mariadb_x" -Directory | Select-Object -First 1
New-Item -ItemType Directory -Force -Path "$Dist\mariadb" | Out-Null
Copy-Item "$($mdTop.FullName)\bin"     "$Dist\mariadb\bin"     -Recurse -Force
Copy-Item "$($mdTop.FullName)\share"   "$Dist\mariadb\share"   -Recurse -Force
Copy-Item "$($mdTop.FullName)\lib"     "$Dist\mariadb\lib"     -Recurse -Force -ErrorAction SilentlyContinue
Copy-Item "$Desktop\my.ini" "$Dist\mariadb\my.ini" -Force

# ---------------------------------------------------------------------------
Step "5/7  Initialise + seed the local database -> mariadb\data-seed"
# Seed on a scratch port (3308) to avoid any stray mysqld on the runtime port (3307).
# The data-seed is port-independent; runtime uses 3307 (see launch.bat / env.desktop).
$seedDir   = "$Dist\mariadb\data-seed"
$plugin    = "$Dist\mariadb\lib\plugin"
$seedPort  = 3308
if (Test-Path $seedDir) { Remove-Item $seedDir -Recurse -Force }
& "$Dist\mariadb\bin\mariadb-install-db.exe" --datadir="$seedDir" 2>&1 | Out-Null
# start temporarily WITH --basedir + --skip-grant-tables (loopback single-user => no auth)
$proc = Start-Process "$Dist\mariadb\bin\mysqld.exe" -ArgumentList "--no-defaults","--basedir=`"$Dist\mariadb`"","--datadir=`"$seedDir`"","--port=$seedPort","--bind-address=127.0.0.1","--skip-grant-tables" -PassThru -WindowStyle Hidden
Start-Sleep -Seconds 7
$mysql = "$Dist\mariadb\bin\mariadb.exe"
& $mysql --no-defaults --plugin-dir="$plugin" -h 127.0.0.1 -P $seedPort -u root -e "CREATE DATABASE IF NOT EXISTS elite_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
# Point the app at the scratch port for seeding, then restore to 3307.
(Get-Content "$Dist\www\.env") -replace '^DB_PORT=.*',"DB_PORT=$seedPort" | Set-Content "$Dist\www\.env" -Encoding ASCII
Push-Location "$Dist\www"; & $Php artisan config:clear 2>&1 | Out-Null; Pop-Location
if (Test-Path "$Desktop\seed.sql") {
  Write-Host "   loading seed.sql ..."
  cmd /c "`"$mysql`" --no-defaults --plugin-dir=`"$plugin`" -h 127.0.0.1 -P $seedPort -u root elite_pos < `"$Desktop\seed.sql`""
} else {
  Write-Host "   no seed.sql -> running migrate against the bundled DB ..."
  Push-Location "$Dist\www"; & $Php artisan migrate --force 2>&1 | Out-Null; Pop-Location
}
(Get-Content "$Dist\www\.env") -replace '^DB_PORT=.*','DB_PORT=3307' | Set-Content "$Dist\www\.env" -Encoding ASCII
# shut down cleanly
& "$Dist\mariadb\bin\mysqladmin.exe" --no-defaults --plugin-dir="$plugin" -h 127.0.0.1 -P $seedPort -u root shutdown 2>&1 | Out-Null
Start-Sleep -Seconds 3
if (-not $proc.HasExited) { Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue }

# ---------------------------------------------------------------------------
Step "6/7  Launchers"
Copy-Item "$Desktop\launch.bat" "$Dist\launch.bat" -Force
Copy-Item "$Desktop\launch.vbs" "$Dist\launch.vbs" -Force

# ---------------------------------------------------------------------------
Step "7/7  Done"
$size = "{0:N0} MB" -f ((Get-ChildItem $Dist -Recurse | Measure-Object Length -Sum).Sum / 1MB)
Write-Host "Assembled: $Dist  ($size)" -ForegroundColor Green
Write-Host "Next: test by running  $Dist\launch.vbs  (or launch.bat to see the console)."
Write-Host "Then package with Inno Setup: open installer.iss and Build (or iscc installer.iss)."
