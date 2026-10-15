@echo off
REM ============================================================================
REM Elite POS / Techsols POS — Switch Site (multi-site on one PC)
REM Lists the sites installed on this PC and lets you pick which one is active.
REM No data is wiped — each site keeps its own database; this just changes which
REM one the app opens. Close the app first, switch, then reopen it.
REM ============================================================================
setlocal
set "BASE=%~dp0"
set "PHP=%BASE%php\php.exe"
set "ART=%BASE%www\artisan"

echo(
echo ====== Techsols POS - Switch Site ======
echo(
"%PHP%" "%ART%" site:switch
echo(
set "SLUG="
set /p "SLUG=Type the site to activate (or just press Enter to cancel): "
if "%SLUG%"=="" (
  echo Cancelled. No change.
  goto end
)
echo(
"%PHP%" "%ART%" site:switch %SLUG%
echo(
echo If the app is open, close and reopen it to load the switched site.
set "OPEN="
set /p "OPEN=Open the app now? (Y/N): "
if /I "%OPEN%"=="Y" start "" "%BASE%launch.vbs"
:end
echo(
pause
endlocal
