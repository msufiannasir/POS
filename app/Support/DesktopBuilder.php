<?php

namespace App\Support;

/**
 * Kicks off a per-site desktop installer build in the background (detached), so neither
 * an HTTP request nor the site-creation flow waits on the ~10-15 min compile.
 *
 * Marks status.json = building immediately, then launches `php artisan site:installer {id}`.
 * Windows-only (the build needs PowerShell + Inno Setup); elsewhere it only records the
 * "building" intent so a separate build agent can pick it up.
 */
class DesktopBuilder
{
    public static function queue(int $id): void
    {
        $dir = storage_path("app/desktop/sites/{$id}");
        @mkdir($dir, 0775, true);
        file_put_contents($dir . '/status.json', json_encode([
            'state' => 'building', 'company' => $id, 'at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT));

        if (stripos(PHP_OS, 'WIN') !== 0) {
            return; // no local build toolchain; a Windows build agent will run site:installer
        }

        self::spawn('site:installer ' . $id, storage_path("logs/installer-{$id}.log"));
    }

    /** Kick off the one-time shared Engine build in the background (~14 min solid compile). */
    public static function queueEngine(): void
    {
        $dir = storage_path('app/desktop/engine');
        @mkdir($dir, 0775, true);
        file_put_contents($dir . '/status.json', json_encode([
            'state' => 'building', 'kind' => 'engine', 'at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT));

        if (stripos(PHP_OS, 'WIN') !== 0) {
            return;
        }

        self::spawn('engine:build', storage_path('logs/engine-build.log'));
    }

    /**
     * Kick off a per-site SINGLE-FILE installer build (engine + that site's data in one .exe)
     * in the background (~10-12 min compile). Backs the one-download-per-site UI.
     */
    public static function queueFull(int $id): void
    {
        $dir = storage_path("app/desktop/full/{$id}");
        @mkdir($dir, 0775, true);

        // A Windows .exe can ONLY be compiled on Windows (PowerShell + Inno Setup). On the
        // Linux cloud, don't write a doomed "building" status (it would just sit until it goes
        // stale and shows "Build failed"). Write a clear "windows_only" status instead so the
        // panel tells the operator exactly what to run on the Windows build machine.
        if (stripos(PHP_OS, 'WIN') !== 0) {
            file_put_contents($dir . '/status.json', json_encode(
                self::windowsOnlyStatus($id), JSON_PRETTY_PRINT
            ));
            return; // the Windows build box runs: php artisan site:publish-installer {id}
        }

        file_put_contents($dir . '/status.json', json_encode([
            'state' => 'building', 'kind' => 'full', 'company' => $id, 'at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT));

        self::spawn('site:full-installer ' . $id, storage_path("logs/full-installer-{$id}.log"));
    }

    /**
     * The status shown when a build is requested on a non-Windows host. Not an error — it's a
     * normal, expected state: installers are compiled on the Windows build machine and published
     * to this panel, which then serves the download.
     */
    public static function windowsOnlyStatus(int $id): array
    {
        return [
            'state'   => 'windows_only',
            'kind'    => 'full',
            'company' => $id,
            'cmd'     => 'php artisan site:publish-installer ' . $id,
            'message' => 'This installer is built on the Windows machine. On that PC run  '
                . 'php artisan site:publish-installer ' . $id
                . '  — it will then appear here to download. (This cloud server is Linux and cannot compile a Windows .exe.)',
            'at'      => now()->toIso8601String(),
        ];
    }

    /** Detach an artisan command so neither HTTP nor site-creation waits on the compile. */
    private static function spawn(string $artisanCmd, string $log): void
    {
        $php = is_file('C:\\xampp\\php\\php.exe') ? 'C:\\xampp\\php\\php.exe' : 'php';
        $artisan = base_path('artisan');
        $inner = '"' . $php . '" "' . $artisan . '" ' . $artisanCmd . ' > "' . $log . '" 2>&1';
        // start "" /B detaches the child; the outer cmd returns immediately.
        $cmd = 'cmd /c start "" /B cmd /c ' . escapeshellarg($inner);
        $h = @popen($cmd, 'r');
        if ($h !== false) {
            pclose($h);
        }
    }
}
