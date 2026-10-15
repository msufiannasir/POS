<?php

namespace App\Support;

/**
 * Self-heal the bundled database on DESKTOP installs.
 *
 * On a desktop build the app and its MariaDB have separate lifecycles: ElitePOS.exe runs only
 * the web server, while launch.bat is what starts MariaDB. So if the app is reached any other
 * way — ElitePOS.exe double-clicked directly, or the served URL opened in a normal browser —
 * the database is down and every request 503s / hangs on the boot spinner.
 *
 * This helper starts the bundled MariaDB (same invocation as launch.bat) when it is found
 * down, so the app recovers on its own within a few seconds regardless of how it was opened.
 * Desktop-only (SYNC_ROLE=desktop) and debounced via a lock file so a burst of boot requests
 * triggers at most one start attempt. No-op on the cloud/XAMPP app.
 */
class DesktopDb
{
    /**
     * Watchdog debounce: don't attempt another start within this many seconds of the last attempt.
     * 8s = long enough that one detached mysqld finishes booting (~3-5s) before another try, short
     * enough that the DB recovers within a few seconds of ever going down (vs the old 20s). Called
     * on EVERY api request (EnsureDesktopDb middleware), so the bundled DB is kept continuously up
     * for the app's whole lifetime — the desktop equivalent of the live server's always-on service.
     */
    private const DEBOUNCE_SECONDS = 8;

    public static function ensureStarted(): void
    {
        if (!self::isDesktop()) {
            return; // cloud / dev build — never touch the DB process
        }

        // Debounce: a page's boot fires ~10 requests at once; only the first should spawn.
        $lock = storage_path('framework/cache/db_autostart.lock');
        $now = time();
        if (is_file($lock) && ($now - (int) @file_get_contents($lock)) < self::DEBOUNCE_SECONDS) {
            return;
        }
        @file_put_contents($lock, (string) $now, LOCK_EX);

        if (DbHealth::isUp()) {
            return; // already running — nothing to do
        }

        $port = (int) (config('database.connections.' . config('database.default') . '.port') ?: 3309);
        // Running, but refusing our password (e.g. its data folder was re-seeded with no password)?
        if (DesktopDbAuth::heal($port)) {
            return;
        }

        $install = dirname(base_path());                 // ...\ElitePOS   (base_path() = ...\ElitePOS\www)
        $mysqld  = $install . DIRECTORY_SEPARATOR . 'mariadb' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'mysqld.exe';
        $basedir = $install . DIRECTORY_SEPARATOR . 'mariadb';
        if (!is_file($mysqld)) {
            return; // not a real desktop bundle (e.g. running under XAMPP) — bail safely
        }

        // Runtime datadir lives in %APPDATA%\<InstallDirName>\data (writable, outside Program
        // Files). PER-SITE: mirror the install folder name (ElitePOS-<slug>, or legacy "ElitePOS")
        // so each single-site app self-heals its OWN database — matching launch.bat's APPDIR. This,
        // together with the per-site DB_PORT read below, is what lets several single-site apps run
        // on one PC without ever colliding on a shared port/database.
        // Created by launch.bat's first run; if missing, seed it from the bundled template so a
        // browser-first / direct-exe launch still works.
        $appdata = rtrim((string) getenv('APPDATA'), '\\/');
        $siteDir = basename($install);  // e.g. ElitePOS-trader-vkqf
        $datadir = $appdata . DIRECTORY_SEPARATOR . $siteDir . DIRECTORY_SEPARATOR . 'data';
        if ($appdata === '' || (!is_dir($datadir) && !self::seedDataDir($install, $datadir))) {
            return;
        }

        // Same as the launcher: login checks on only when a super-admin password is set.
        $args = sprintf(
            '--no-defaults --basedir="%s" --datadir="%s" --port=%d --bind-address=127.0.0.1 %s--sql-mode=NO_ENGINE_SUBSTITUTION --max-allowed-packet=256M',
            $basedir,
            $datadir,
            $port,
            DesktopDbAuth::password() === '' ? '--skip-grant-tables ' : ''
        );
        // start "" /B detaches mysqld so the request returns immediately; the SPA's ping
        // retries pick up the DB a few seconds later.
        $cmd = 'cmd /c start "" /B "' . $mysqld . '" ' . $args;
        @pclose(@popen($cmd, 'r'));
    }

    private static function isDesktop(): bool
    {
        return stripos(PHP_OS, 'WIN') === 0 && (string) env('SYNC_ROLE') === 'desktop';
    }

    /** First-run: copy the bundled empty-but-migrated template datadir into %APPDATA%. */
    private static function seedDataDir(string $install, string $datadir): bool
    {
        $seed = $install . DIRECTORY_SEPARATOR . 'mariadb' . DIRECTORY_SEPARATOR . 'data-seed';
        if (!is_dir($seed)) {
            return false;
        }
        @mkdir(dirname($datadir), 0775, true);
        // robocopy is the most reliable recursive copy on Windows for a live-ish datadir.
        $cmd = 'cmd /c robocopy "' . $seed . '" "' . $datadir . '" /E /NFL /NDL /NJH /NJS >nul 2>&1';
        @exec($cmd);
        return is_dir($datadir);
    }
}
