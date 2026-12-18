<#
  Elite POS - PER-SITE DATA PACK build (seconds, not minutes).

  Packages ONE company's data seed + its per-site .env into a tiny installer that drops them
  into an already-installed Engine (see build-engine.ps1) and triggers a reseed on next
  launch. No engine recompile => this takes seconds.

  The caller supplies the seed (from: php artisan site:export <id>) and the cloud sync token.

  Output:
    deploy/desktop/build/dist-site-<id>/Elite-POS-<slug>-Data.exe[.done]

  Usage:
    powershell -ExecutionPolicy Bypass -File build-datapack.ps1 -CompanyId 16 -Slug trader-vkqf -Token <tok> -SeedFile C:\path\site-16.sql [-CloudUrl https://...] [-SkipCompile]
#>
param(
  [Parameter(Mandatory=$true)][int]$CompanyId,
  [Parameter(Mandatory=$true)][string]$Slug,
  [Parameter(Mandatory=$true)][string]$Token,
  [Parameter(Mandatory=$true)][string]$SeedFile,
  [string]$CloudUrl = "https://techsolspos.techsolsint.com",
  [switch]$SkipCompile
)
$ErrorActionPreference = "Continue"
$App     = "C:\xampp\htdocs\elite"
$Desktop = "$App\deploy\desktop"
$Build   = "$Desktop\build"
$OutDir  = "$Build\dist-site-$CompanyId"
$SrcDir  = "$OutDir\datapack-src"

function Step($m){ Write-Host "`n==== $m ====" -ForegroundColor Cyan }

if (-not (Test-Path $SeedFile)) { throw "Seed file not found: $SeedFile" }

Step "1/3 Stage the data pack source (seed + per-site .env)"
if (Test-Path $OutDir) { Remove-Item $OutDir -Recurse -Force }
New-Item -ItemType Directory -Force -Path $SrcDir | Out-Null
Copy-Item $SeedFile "$SrcDir\data-seed.sql" -Force
# Ship the export manifest alongside so the Engine can verify the import at reseed time.
if (Test-Path "$SeedFile.counts") { Copy-Item "$SeedFile.counts" "$SrcDir\data-seed.sql.counts" -Force }

# Per-site .env = the desktop template + a fresh APP_KEY + this site's sync role/token.
# (A fresh key per site matches build-site.ps1's proven behaviour; Passport login tokens are
# signed by the engine's oauth RSA keys, not APP_KEY, so offline login is unaffected.)
$e = Get-Content "$Desktop\env.desktop" -Raw
$kb = New-Object byte[] 32
[System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($kb)
$appKey = 'base64:' + [Convert]::ToBase64String($kb)
$e = $e -replace '(?m)^APP_KEY=.*$', ('APP_KEY=' + $appKey)
if ($e -match '(?m)^SYNC_ROLE=') { $e = $e -replace '(?m)^SYNC_ROLE=.*','SYNC_ROLE=desktop' } else { $e = $e.TrimEnd() + "`r`nSYNC_ROLE=desktop`r`n" }
# ADD-if-missing (not just replace): a bare -replace is a no-op when the line is
# absent, which shipped installs with an EMPTY base_url → permanent false "Offline"
# + no sync. Append the line when it isn't already present.
if ($e -match '(?m)^CLOUD_SYNC_BASE_URL=') { $e = $e -replace '(?m)^CLOUD_SYNC_BASE_URL=.*', ('CLOUD_SYNC_BASE_URL=' + $CloudUrl) } else { $e = $e.TrimEnd() + "`r`nCLOUD_SYNC_BASE_URL=$CloudUrl`r`n" }
if ($e -match '(?m)^CLOUD_SYNC_TOKEN=')    { $e = $e -replace '(?m)^CLOUD_SYNC_TOKEN=.*',    ('CLOUD_SYNC_TOKEN=' + $Token) }    else { $e = $e.TrimEnd() + "`r`nCLOUD_SYNC_TOKEN=$Token`r`n" }
$e = $e -replace '(?m)^DB_PORT=.*','DB_PORT=3309'
# DB name: a pack installs into the DEFAULT `elite_pos` so a normal SINGLE-SITE install works out
# of the box (launch.bat imports the seed into elite_pos, and www\.env points at elite_pos → they
# match → login works on any PC). SITE_SLUG + SITE_DB are extra hints used ONLY by the multi-site
# path (site:install-pack), which puts a 2nd/3rd site into its own `site_<companyId>` database.
$e = $e -replace '(?m)^DB_DATABASE=.*', 'DB_DATABASE=elite_pos'
if ($e -match '(?m)^SITE_SLUG=') { $e = $e -replace '(?m)^SITE_SLUG=.*', ('SITE_SLUG=' + $Slug) } else { $e = $e.TrimEnd() + "`r`nSITE_SLUG=$Slug`r`n" }
if ($e -match '(?m)^SITE_DB=')   { $e = $e -replace '(?m)^SITE_DB=.*',   ('SITE_DB=site_' + $CompanyId) } else { $e = $e.TrimEnd() + "`r`nSITE_DB=site_$CompanyId`r`n" }
Set-Content "$SrcDir\site.env" $e -Encoding ASCII

$seedMb = [Math]::Round((Get-Item "$SrcDir\data-seed.sql").Length / 1MB, 2)
Write-Host "staged seed=$seedMb MB + site.env for company $CompanyId / $Slug"

if ($SkipCompile) {
  Step "3/3 SKIPPED compile (-SkipCompile). Data pack source ready at: $SrcDir"
  return
}

Step "2/3 Compile the data pack with Inno Setup (a few MB -> seconds)"
$iscc = "$env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe"
$outBase = "Elite-POS-$Slug-Data"
$isccArgs = @("/dSlug=$Slug", "/dSourceDir=$SrcDir", "/dOutputDir=$OutDir", "/dOutputBaseFilename=$outBase", "/dAppName=Elite POS Data - $Slug", "datapack.iss")
Push-Location $Desktop
& $iscc @isccArgs 2>&1 | Select-Object -Last 5
Pop-Location

Step "3/3 Verify"
$exe = "$OutDir\$outBase.exe"
if (Test-Path $exe) {
  $bytes = (Get-Item $exe).Length
  # A data pack is tiny but never empty; a few KB floor just catches a totally failed compile.
  if ($bytes -lt 50KB) { throw ("Data pack suspiciously small ({0:N0} bytes) - compile failed" -f $bytes) }
  # Completion marker (same contract as the engine): the recovery path trusts a built pack
  # only when this marker is present.
  Set-Content -Path "$exe.done" -Value $bytes -Encoding ASCII
  Write-Host ("DONE -> {0} ({1:N2} MB)" -f $exe, ($bytes/1MB)) -ForegroundColor Green
}
else { throw "Data pack not produced" }
