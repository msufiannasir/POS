<?php

namespace App\Support;

use Illuminate\Support\Facades\Artisan;

/**
 * Run pending DB migrations on DESKTOP installs after an OTA code update — from the APP itself,
 * so a code update that adds tables/columns (e.g. the stock-sync ledger) takes effect with NO
 * reinstall and WITHOUT depending on launch.bat (which an OTA update can't replace — it only
 * swaps the www code tree).
 *
 * Triggered (debounced) from the EnsureDesktopDb watchdog on API requests, right after the DB is
 * ensured up. It compares the running code's version (www/version.txt, which an OTA update swaps
 * in) against a marker kept in %APPDATA% (which SURVIVES the www swap). When they differ it runs
 * `migrate --force` ONCE — which only applies PENDING migrations (idempotent, never touches
 * existing data) — then records the version so later requests are a cheap no-op. Inert on the
 * cloud (SYNC_ROLE != desktop) and on non-Windows hosts.
 */
class DesktopMigrator
{
    /** Don't retry a failed/half migrate within this many seconds (burst of post-update requests). */
    private const DEBOUNCE_SECONDS = 30;

    public static function ensureMigrated(): void
    {
        if (stripos(PHP_OS, 'WIN') !== 0 || (string) env('SYNC_ROLE') !== 'desktop') {
            return; // cloud / dev / non-Windows — migrations are handled there the normal way
        }

        $marker = self::markerFile();
        if ($marker === null) {
            return;
        }

        $current = self::currentVersion();
        $applied = is_file($marker) ? trim((string) @file_get_contents($marker)) : '';
        if ($applied !== '' && $applied === $current) {
            return; // already migrated for this code version — the hot-path no-op
        }

        // Debounce: a page's boot fires many requests at once; only one should attempt migrate.
        $lock = storage_path('framework/cache/migrate_autorun.lock');
        $now = time();
        if (is_file($lock) && ($now - (int) @file_get_contents($lock)) < self::DEBOUNCE_SECONDS) {
            return;
        }
        @file_put_contents($lock, (string) $now, LOCK_EX);

        // The DB must be up to migrate. If it isn't yet (EnsureDesktopDb may have just spawned it),
        // skip — a later request runs this once MariaDB is accepting connections.
        if (!DbHealth::isUp()) {
            return;
        }

        try {
            Artisan::call('migrate', ['--force' => true]);
            @file_put_contents($marker, $current, LOCK_EX); // record success so we don't re-run
        } catch (\Throwable $e) {
            // Leave the marker unset so it retries on a later request (never breaks the request).
        }
    }

    /** The running code's version (www/version.txt). An OTA update swaps www, so this changes. */
    private static function currentVersion(): string
    {
        $v = trim((string) @file_get_contents(base_path('version.txt')));
        return $v !== '' ? $v : 'unknown';
    }

    /** Marker kept in %APPDATA%\<InstallDirName> so it SURVIVES the OTA www swap. */
    private static function markerFile(): ?string
    {
        $appdata = rtrim((string) getenv('APPDATA'), '\\/');
        if ($appdata === '') {
            return null;
        }
        $siteDir = basename(dirname(base_path())); // ...\ElitePOS-<slug>\www -> ElitePOS-<slug>
        $dir = $appdata . DIRECTORY_SEPARATOR . $siteDir;
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir . DIRECTORY_SEPARATOR . '.migrated_version';
    }
}
