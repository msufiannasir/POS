@echo off
REM ============================================================================
REM Techsols POS — start the Windows BUILD AGENT (auto-builds new shops' installers).
REM Double-click this, or add it to Windows startup / Task Scheduler, so the build
REM PC watches production and builds an installer for any new shop automatically.
REM   - default: polls every 5 minutes, runs forever
REM   - edit the IntervalMinutes below to change the poll frequency
REM ============================================================================
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0build-agent.ps1" -IntervalMinutes 5
pause
