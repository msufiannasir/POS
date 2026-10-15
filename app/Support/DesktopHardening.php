<?php

namespace App\Support;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;

/**
 * One-time security clean-up of an already-installed DESKTOP app (delivered by OTA — launch.bat
 * is outside www and can't be updated, so this runs from the app, beside DesktopMigrator).
 *
 * Installers built before 4.1.8 copied nearly the whole server tree into www, including:
 *   - storage/oauth-private.key            the CLOUD's Passport signing key (forges cloud logins)
 *   - storage/app/code-update/publisher-private.key   the OTA signing key (forges updates)
 *   - storage/app/*.sql                    database dumps of the server
 *   - .env.* copies, *.md plans, resources/src (Vue source), quary/, backups/, scripts/
 * OTA apply carries storage/ forward and keeps the old tree as www.bak, so these persist.
 *
 * This removes them from www and www.bak and gives the install its OWN Passport keys (any keys
 * work: the desktop only verifies tokens it issued itself; the cloud-sync token is verified by
 * the cloud, not here). Side effect: local users are asked to log in again, once.
 *
 * Also guarantees Passport keys exist on a fresh install (new builds ship none). Runs before the
 * auth guard on every API request (EnsureDesktopDb); a marker makes later calls a no-op.
 */
class DesktopHardening
{
    private const LEVEL = '1';

    public static function ensureHardened(): void
    {
        if (stripos(PHP_OS, 'WIN') !== 0 || (string) env('SYNC_ROLE') !== 'desktop') {
            return;
        }

        $marker  = storage_path('app/.hardened');
        $hasKeys = is_file(storage_path('oauth-private.key')) && is_file(storage_path('oauth-public.key'));
        if ($hasKeys && is_file($marker) && trim((string) @file_get_contents($marker)) === self::LEVEL) {
            return;
        }

        $fs = new Filesystem();
        foreach ([base_path(), dirname(base_path()) . DIRECTORY_SEPARATOR . 'www.bak'] as $root) {
            if (is_dir($root)) {
                self::purge($fs, $root, $root !== base_path());
            }
        }

        try {
            Artisan::call('passport:keys', ['--force' => true]);
            @file_put_contents($marker, self::LEVEL, LOCK_EX);
        } catch (\Throwable $e) {
            // No marker -> retried on the next request.
        }
    }

    /** Delete leaked secrets/junk under one www tree. $isBackup: also drop its Passport key copy. */
    private static function purge(Filesystem $fs, string $root, bool $isBackup): void
    {
        $files = array_merge(
            [$root . '/storage/app/code-update/publisher-private.key'],
            glob($root . '/storage/app/*.sql') ?: [],
            glob($root . '/.env.*') ?: [],
            glob($root . '/*.{md,sql,stackdump,log}', GLOB_BRACE) ?: [],
            [$root . '/admin-panel-preview.html'],
            $isBackup ? [$root . '/storage/oauth-private.key'] : []
        );
        foreach ($files as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        // (not deploy/: www ships deploy/desktop/launch.bat + launch.vbs as the launcher template)
        foreach (['resources/src', 'quary', 'backups', 'scripts', 'tests'] as $dir) {
            if (is_dir($root . '/' . $dir)) {
                $fs->deleteDirectory($root . '/' . $dir);
            }
        }
    }
}
