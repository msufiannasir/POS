<?php

namespace App\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Password for a DESKTOP install's bundled MariaDB, controlled from the super-admin panel.
 *
 * Source of truth on the PC: %APPDATA%\<InstallDirName>\db.secret (letters+digits). It sits
 * outside www, so an OTA swap or a re-run data pack (which rewrites www\.env) never loses it,
 * and it is read by everything that talks to the DB:
 *   - config/database.php           (configPassword)
 *   - the launcher                   (starts mysqld WITHOUT --skip-grant-tables when it exists)
 *   - DesktopDb::ensureStarted()     (same, for its self-heal restart)
 * No file = no password = the original behaviour (--skip-grant-tables), so a site without a
 * password set runs exactly as before.
 *
 * apply() runs at the end of sync:pull with the cloud's {version, password}. Order is chosen so
 * the app can never be locked out of its own DB: ALTER the root users -> prove a NEW connection
 * works with the new password -> only then write db.secret (any failure reverts the ALTER).
 * It waits until the install runs on the current launcher (DesktopLauncher), because an older
 * launch.bat shuts MariaDB down without a password and would leave it orphaned.
 *
 * Note: this keeps people from opening the shop's DB with a tool; it is not encryption. Someone
 * with full control of the PC can still read db.secret or restart MariaDB without grants.
 */
class DesktopDbAuth
{
    public static function isDesktop(): bool
    {
        return stripos(PHP_OS, 'WIN') === 0 && (string) env('SYNC_ROLE') === 'desktop';
    }

    /** config/database.php: the desktop secret if present, else the .env value. */
    public static function configPassword($fallback)
    {
        if (!self::isDesktop()) {
            return $fallback;
        }
        $pw = self::password();
        return $pw !== '' ? $pw : $fallback;
    }

    /** Current password from db.secret ('' = none). */
    public static function password(): string
    {
        $f = self::file('db.secret');
        $pw = $f !== null && is_file($f) ? trim((string) @file_get_contents($f)) : '';
        return preg_match('/^[A-Za-z0-9]{1,64}$/', $pw) ? $pw : '';
    }

    /** The super-admin password version this install has applied (0 = never). */
    public static function appliedVersion(): int
    {
        $f = self::file('.db_pw_version');
        return $f !== null && is_file($f) ? (int) trim((string) @file_get_contents($f)) : 0;
    }

    /**
     * Apply the cloud's desired password. Returns a one-line status for the sync:pull output.
     *
     * @param array{version?:int,password?:string}|null $spec
     */
    public static function apply(?array $spec): string
    {
        if (!self::isDesktop() || !$spec || !isset($spec['version'])) {
            return 'no desktop DB password info';
        }
        $version = (int) $spec['version'];
        $desired = (string) ($spec['password'] ?? '');
        if ($desired !== '' && !preg_match('/^[A-Za-z0-9]{12,64}$/', $desired)) {
            return 'DB password from cloud has an invalid format — ignored';
        }
        // Legacy switchable multi-site engine (install folder "ElitePOS", sites in %APPDATA%\ElitePOS\
        // sites, all sharing ONE MariaDB): one site's password would lock the others out, so it is
        // not supported there. Single-site installs (ElitePOS-<slug>) each have their own MariaDB.
        $sites = glob(rtrim((string) getenv('APPDATA'), '\\/') . '\\ElitePOS\\sites\\*.env') ?: [];
        if (basename(dirname(base_path())) === 'ElitePOS' && count($sites) > 0) {
            return 'DB password not supported on a multi-site install — skipped';
        }

        $current = self::password();
        if ($desired === $current) {
            self::writeFile('.db_pw_version', (string) $version);
            return $desired === '' ? 'DB password: none' : 'DB password: up to date';
        }
        if (!DesktopLauncher::isCurrentSession()) {
            return 'DB password change waits for the next app restart (launcher update)';
        }

        $conn = config('database.default');
        $port = (int) config("database.connections.$conn.port");
        try {
            self::setRootPassword(DB::connection()->getPdo(), $desired);
        } catch (\Throwable $e) {
            return 'DB password not applied: ' . $e->getMessage();
        }

        // Prove a brand-new connection works with the new password before anything relies on it.
        if (!self::canConnect($port, $desired) || !self::writeSecret($desired)) {
            try {
                self::setRootPassword(self::pdo($port, $desired) ?? DB::connection()->getPdo(), $current);
            } catch (\Throwable $e) {
                // Nothing more to try; the next pull retries from the same state.
            }
            return 'DB password not applied (verification failed — reverted)';
        }

        self::writeFile('.db_pw_version', (string) $version);
        config(["database.connections.$conn.password" => $desired]);
        DB::purge($conn);
        if (app()->configurationIsCached()) {
            Artisan::call('config:clear');
        }

        return $desired === '' ? 'DB password removed' : 'DB password applied';
    }

    /**
     * Repair a mismatch where db.secret has a password but the database has none (e.g. the data
     * folder was re-seeded from the bundled template). Called on the DB-down path only.
     */
    public static function heal(int $port): bool
    {
        $pw = self::password();
        if (!self::isDesktop() || $pw === '' || self::canConnect($port, $pw)) {
            return false;
        }
        $pdo = self::pdo($port, '');
        if ($pdo === null) {
            return false;
        }
        try {
            self::setRootPassword($pdo, $pw);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Set the password on every root@host account. Works even if MariaDB runs --skip-grant-tables. */
    private static function setRootPassword(\PDO $pdo, string $pw): void
    {
        // In --skip-grant-tables mode ALTER USER is refused until the grant tables are loaded;
        // FLUSH PRIVILEGES loads them (and from then on the server checks passwords).
        $pdo->exec('FLUSH PRIVILEGES');
        $hosts = $pdo->query("SELECT Host FROM mysql.global_priv WHERE User = 'root'")->fetchAll(\PDO::FETCH_COLUMN);
        if (!$hosts) {
            throw new \RuntimeException('no root account found');
        }
        foreach ($hosts as $host) {
            // $pw is [A-Za-z0-9]* (validated); quote() covers the host too.
            $pdo->exec('ALTER USER ' . $pdo->quote('root') . '@' . $pdo->quote($host) . ' IDENTIFIED BY ' . $pdo->quote($pw));
        }
    }

    private static function pdo(int $port, string $pw): ?\PDO
    {
        try {
            return new \PDO("mysql:host=127.0.0.1;port=$port", 'root', $pw, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 5]);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function canConnect(int $port, string $pw): bool
    {
        return self::pdo($port, $pw) !== null;
    }

    private static function writeSecret(string $pw): bool
    {
        $f = self::file('db.secret');
        if ($f === null) {
            return false;
        }
        if ($pw === '') {
            return !is_file($f) || @unlink($f);
        }
        return self::writeFile('db.secret', $pw) && self::password() === $pw;
    }

    /** Atomic write into %APPDATA%\<site>\ (temp file + rename). */
    private static function writeFile(string $name, string $content): bool
    {
        $f = self::file($name);
        if ($f === null) {
            return false;
        }
        $tmp = $f . '.tmp';
        return @file_put_contents($tmp, $content, LOCK_EX) !== false && @rename($tmp, $f);
    }

    /** %APPDATA%\<InstallDirName>\<name> — same folder launch.bat calls APPDIR. */
    private static function file(string $name): ?string
    {
        $appdata = rtrim((string) getenv('APPDATA'), '\\/');
        if ($appdata === '') {
            return null;
        }
        $dir = $appdata . DIRECTORY_SEPARATOR . basename(dirname(base_path()));
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir . DIRECTORY_SEPARATOR . $name;
    }
}
