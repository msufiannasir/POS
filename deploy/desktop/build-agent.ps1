<#
  Techsols POS - Windows BUILD AGENT.

  The live cloud is Linux and cannot compile a Windows .exe, so every new shop's installer must
  be built on a Windows PC. This agent removes that manual step: it watches production and
  automatically builds + publishes an installer for any shop that does not have one yet - so a
  newly-created customer gets a downloadable installer on its own, ~15 min after you create it.

  Each cycle:
    1. ask prod which shops lack an installer   (ssh: php artisan site:pending-installers)
    2. for each, run                            (php artisan site:publish-installer {id})
       -- build-site.ps1 compiles it + it uploads itself to the live Download button
    3. wait -IntervalMinutes, then repeat.

  Sequential (one heavy LZMA compile at a time). Single-instance (lock file). A failed build is
  logged and retried on the next cycle. Keep this PC on for new shops to build automatically.

  Usage (on the Windows build PC):
    powershell -ExecutionPolicy Bypass -File deploy\desktop\build-agent.ps1                 # run forever, poll every 5 min
    powershell -ExecutionPolicy Bypass -File deploy\desktop\build-agent.ps1 -IntervalMinutes 10
    powershell -ExecutionPolicy Bypass -File deploy\desktop\build-agent.ps1 -Once           # one pass then exit (for Task Scheduler)
#>
param(
  [int]$IntervalMinutes = 5,
  [switch]$Once,
  [string]$SshHost   = "156.67.215.205",
  [string]$SshPort   = "65002",
  [string]$SshUser   = "u758203212",
  [string]$RemoteApp = "domains/techsolsint.com/public_html/techsolspos",
  [string]$SshKey    = "$env:USERPROFILE\.ssh\id_ed25519"
)

$App  = "C:\xampp\htdocs\elite"
$Log  = "$App\deploy\desktop\build\build-agent.log"
$Lock = "$App\deploy\desktop\build\build-agent.lock"

function Log($m) {
  $stamp = Get-Date -Format "yyyy-MM-dd HH:mm:ss"
  $line  = "[" + $stamp + "] " + $m
  Write-Host $line
  try { Add-Content -Path $Log -Value $line -ErrorAction SilentlyContinue } catch {}
}

# --- single instance: don't let two agents build at once ---
if (Test-Path $Lock) {
  $pidOld = (Get-Content $Lock -ErrorAction SilentlyContinue | Select-Object -First 1)
  if ($pidOld -and (Get-Process -Id $pidOld -ErrorAction SilentlyContinue)) {
    Log ("Another build-agent (PID " + $pidOld + ") is already running. Exiting.")
    exit 0
  }
}
Set-Content -Path $Lock -Value $PID
Log ("Build agent started (PID " + $PID + "). Interval = " + $IntervalMinutes + " min. Once = " + $Once + ".")

try {
  do {
    Log "Polling prod for shops that need an installer..."
    $sshArgs = @(
      "-p", $SshPort, "-i", $SshKey,
      "-o", "StrictHostKeyChecking=accept-new", "-o", "BatchMode=yes", "-o", "ConnectTimeout=25",
      "$SshUser@$SshHost", "cd $RemoteApp && php artisan site:pending-installers"
    )
    $raw = & ssh @sshArgs 2>&1
    # Parse ONLY bare-integer lines (robust against any stray artisan output).
    $ids = @($raw | ForEach-Object { if ("$_" -match '^\s*(\d+)\s*$') { [int]$matches[1] } }) | Where-Object { $_ -gt 0 }

    if ($ids.Count -eq 0) {
      Log "Up to date - every active shop already has an installer."
    } else {
      Log ("Shops needing a build: " + ($ids -join ", "))
      foreach ($id in $ids) {
        Log ("===== Building shop #" + $id + " (site:publish-installer) =====")
        Push-Location $App
        & php artisan site:publish-installer $id 2>&1 | ForEach-Object {
          Write-Host $_
          try { Add-Content -Path $Log -Value $_ -ErrorAction SilentlyContinue } catch {}
        }
        $rc = $LASTEXITCODE
        Pop-Location
        if ($rc -eq 0) { Log ("===== shop #" + $id + " PUBLISHED OK =====") }
        else           { Log ("===== shop #" + $id + " FAILED (exit " + $rc + ") - will retry next cycle =====") }
      }
    }

    if (-not $Once) {
      Log ("Sleeping " + $IntervalMinutes + " min before the next poll...")
      Start-Sleep -Seconds ($IntervalMinutes * 60)
    }
  } while (-not $Once)
}
finally {
  Remove-Item $Lock -ErrorAction SilentlyContinue
  Log "Build agent stopped."
}
