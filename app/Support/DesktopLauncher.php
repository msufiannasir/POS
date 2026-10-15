<?php

namespace App\Support;

/**
 * Keeps a DESKTOP install's launcher current through OTA updates.
 *
 * The launcher (launch.bat) lives beside www, so an OTA code swap never replaced it, and it can't
 * be rewritten in place: cmd.exe reads a running .bat by byte offset, so editing it while the app
 * is open garbles whatever runs after the window closes. Instead the app renders the template
 * shipped in www (deploy/desktop/launch.bat, with this site's folder + DB port filled in exactly
 * like build-site.ps1 does) to a NEW content-hashed file, launcher-<hash>.bat, and repoints
 * launch.vbs (which every shortcut runs, and which is only read at start-up) at it. The running
 * launcher is never touched; the next start uses the new one.
 *
 * The launcher writes its own file name to %APPDATA%\<site>\running-launcher.txt at start-up,
 * so isCurrentSession() can tell whether the open session was started by the current launcher.
 */
class DesktopLauncher
{
    /** Make sure launcher-<hash>.bat exists and launch.vbs points at it. Cheap no-op once current. */
    public static function ensureCurrent(): void
    {
        $r = self::render();
        if ($r === null) {
            return;
        }
        [$name, $bat, $vbs] = $r;
        $install = dirname(base_path());

        if (!is_file($install . '\\' . $name) && !self::atomicWrite($install . '\\' . $name, $bat)) {
            return;
        }
        if ((string) @file_get_contents($install . '\\launch.vbs') !== $vbs) {
            self::atomicWrite($install . '\\launch.vbs', $vbs);
        }

        // Tidy older generations, keeping the current one and whichever started this session.
        $keep = [strtolower($name), strtolower(self::runningLauncher())];
        foreach (glob($install . '\\launcher-*.bat') ?: [] as $old) {
            if (!in_array(strtolower(basename($old)), $keep, true)) {
                @unlink($old);
            }
        }
    }

    /** Was the open session started by the current launcher? */
    public static function isCurrentSession(): bool
    {
        $r = self::render();
        return $r !== null && strcasecmp(self::runningLauncher(), $r[0]) === 0;
    }

    /** @return array{0:string,1:string,2:string}|null [launcher file name, .bat content, .vbs content] */
    private static function render(): ?array
    {
        if (!DesktopDbAuth::isDesktop()) {
            return null;
        }
        $tplBat = base_path('deploy/desktop/launch.bat');
        $tplVbs = base_path('deploy/desktop/launch.vbs');
        if (!is_file($tplBat) || !is_file($tplVbs)) {
            return null;
        }

        $site = basename(dirname(base_path()));   // ElitePOS-<slug>, or "ElitePOS" for the engine
        $port = (int) config('database.connections.' . config('database.default') . '.port') ?: 3309;
        // Same literal replacements as build-site.ps1 step 6 (identity for a default engine install).
        $bat = strtr((string) file_get_contents($tplBat), [
            'set "APPDIR=%APPDATA%\\ElitePOS"'      => 'set "APPDIR=%APPDATA%\\' . $site . '"',
            'set "DBPORT=3309"'                     => 'set "DBPORT=' . $port . '"',
            '*ElitePOS*mariadb*'                    => '*' . $site . '*mariadb*',
            '%APPDATA%\\ElitePOS\\sync-token.log'   => '%APPDATA%\\' . $site . '\\sync-token.log',
        ]);
        $bat = str_replace(["\r\n", "\n"], ["\n", "\r\n"], $bat);   // cmd.exe wants CRLF
        $name = 'launcher-' . substr(sha1($bat), 0, 10) . '.bat';
        $vbs = str_replace('\\launch.bat', '\\' . $name, (string) file_get_contents($tplVbs));

        return [$name, $bat, $vbs];
    }

    private static function runningLauncher(): string
    {
        $f = rtrim((string) getenv('APPDATA'), '\\/') . '\\' . basename(dirname(base_path())) . '\\running-launcher.txt';
        return is_file($f) ? trim((string) @file_get_contents($f)) : '';
    }

    private static function atomicWrite(string $path, string $content): bool
    {
        $tmp = $path . '.tmp';
        return @file_put_contents($tmp, $content) !== false && @rename($tmp, $path);
    }
}
