<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use DB;

/**
 * Automatic daily backup engine for the DESKTOP shop app.
 *
 * Per the plan policy (config/plans.php):
 *   - Basic : no automatic backup (manual only)           -> this engine is a no-op.
 *   - Max   : daily local backup + cloud copy kept 1 MONTH (30 days).
 *   - Pro   : daily local backup + cloud copy kept 1 WEEK  (7 days).
 *
 * What it does, once per calendar day, on a desktop install only:
 *   1. mysqldump the shop's database to a DATED file in storage/app/backups/.
 *   2. If the plan has cloud backups AND a OneDrive folder is configured for the shop,
 *      copy the dump into that folder (OneDrive then syncs it to the cloud automatically).
 *   3. Purge local dumps older than LOCAL_RETENTION_DAYS, and cloud-folder dumps older than
 *      the plan's cloud_retention_days.
 *
 * Triggered two ways (the desktop has no always-on cron, like CreditProofPurge):
 *   - opportunistically from EnsureDesktopDb (once/day, spawned DETACHED so it never blocks a
 *     request — a dump can take a few seconds);
 *   - via the `backup:daily` artisan command (also wired into the scheduler).
 *
 * Completely inert on the cloud server (not a desktop) and for Basic shops.
 */
class BackupEngine
{
    const LOCAL_DIR            = 'app/backups';      // under storage_path()
    const LOCAL_RETENTION_DAYS = 30;                 // keep local dailies 30 days (disk is cheap)
    const DEBOUNCE_KEY         = 'daily_backup_last_run';

    /**
     * Opportunistic hook (called from EnsureDesktopDb). Desktop-only, at most once per day,
     * and NON-BLOCKING: it spawns the artisan command detached so the triggering request
     * returns immediately. Never throws.
     */
    public static function runOncePerDay(): void
    {
        try {
            if (!DesktopLicense::isDesktop()) return;              // cloud server / non-desktop: skip
            if (!Cache::add(self::DEBOUNCE_KEY, 1, Carbon::now()->addDay())) return; // already ran today

            // Spawn detached so a multi-second dump never blocks this request (Windows desktop).
            $php     = PHP_BINARY;
            $artisan = base_path('artisan');
            $spawn   = 'cmd /c start "" /B ' . escapeshellarg($php) . ' ' . escapeshellarg($artisan) . ' backup:daily';
            $h = @popen($spawn, 'r');
            if ($h !== false) { @pclose($h); return; }

            // Fallback: run inline if the detached spawn couldn't start.
            self::run();
        } catch (\Throwable $e) {
            // opportunistic cleanup must never surface to the user
        }
    }

    /**
     * Do the actual backup + retention. Returns a small status array (also logged). Safe to call
     * repeatedly; never throws.
     */
    public static function run(?int $companyId = null, bool $force = false): array
    {
        $companyId = $companyId ?: self::resolveCompanyId();
        try {
            $plan = self::resolvePlan();
            $def  = \App\Support\Plans::get($plan) ?: \App\Support\Plans::get('basic');

            // $force (super-admin "Backup now") runs regardless of the plan's auto-backup policy.
            if (!$force && empty($def['daily_local_backup'])) {
                return ['status' => 'skipped', 'reason' => "plan '$plan' has no automatic daily backup"];
            }

            $dir = storage_path(self::LOCAL_DIR);
            if (!is_dir($dir)) @mkdir($dir, 0775, true);

            $file      = 'backup-' . ($companyId ?: 'x') . '-' . Carbon::now()->format('Y-m-d_His') . '.sql';
            $localPath = $dir . DIRECTORY_SEPARATOR . $file;

            $ok = self::dumpDatabase($localPath);
            if (!$ok) {
                $r = ['status' => 'error', 'reason' => 'mysqldump produced no output', 'plan' => $plan];
                self::recordResult($companyId, 'local', $r);
                return $r;
            }

            $result = ['status' => 'ok', 'plan' => $plan, 'local' => $localPath, 'cloud' => null,
                       'size_mb' => (int) ceil(((int) @filesize($localPath)) / (1024 * 1024)), 'file' => $file];

            // Cloud copy into the OneDrive folder (OneDrive uploads it automatically).
            $cloudFolder = self::cloudFolder();
            if (!empty($def['cloud_backup']) && $cloudFolder) {
                if (!is_dir($cloudFolder)) @mkdir($cloudFolder, 0775, true);
                $cloudPath = rtrim($cloudFolder, '/\\') . DIRECTORY_SEPARATOR . $file;
                if (@copy($localPath, $cloudPath)) {
                    $result['cloud'] = $cloudPath;
                }
                // Purge cloud copies older than the plan's retention (1 week / 1 month).
                if (!empty($def['cloud_retention_days'])) {
                    self::purge($cloudFolder, (int) $def['cloud_retention_days']);
                }
            }

            // Purge local dailies older than our local retention window.
            self::purge($dir, self::LOCAL_RETENTION_DAYS);

            Log::info('BackupEngine ran', $result);
            self::recordResult($companyId, $result['cloud'] ? 'cloud' : 'local', $result);
            return $result;
        } catch (\Throwable $e) {
            Log::warning('BackupEngine failed: ' . $e->getMessage());
            $r = ['status' => 'error', 'reason' => $e->getMessage()];
            self::recordResult($companyId, 'local', $r);
            return $r;
        }
    }

    /** The company this backup is for — the settings row's company, else newest, else null. */
    private static function resolveCompanyId(): ?int
    {
        try {
            $cid = DB::table('settings')->value('company_id');
            if ($cid) return (int) $cid;
            $cid = DB::table('companies')->orderByDesc('id')->value('id');
            return $cid ? (int) $cid : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Write a backup-health ledger row from a run() result. Never throws; no-op if table missing. */
    public static function recordResult(?int $companyId, string $kind, array $result): void
    {
        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('company_backups')) return;
            $status = ($result['status'] ?? '') === 'ok' ? 'completed'
                    : (($result['status'] ?? '') === 'skipped' ? 'skipped' : 'failed');
            if ($status === 'skipped') return; // don't clutter the ledger with policy skips
            DB::table('company_backups')->insert([
                'company_id'  => $companyId,
                'kind'        => $kind,
                'status'      => $status,
                'size_mb'     => $result['size_mb'] ?? null,
                'filename'    => $result['file'] ?? null,
                'path'        => $result['local'] ?? null,
                'error'       => $status === 'failed' ? ($result['reason'] ?? 'unknown') : null,
                'started_at'  => Carbon::now(),
                'finished_at' => Carbon::now(),
                'created_at'  => Carbon::now(),
                'updated_at'  => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            // ledger write must never break a backup
        }
    }

    /** The shop's plan — from its settings row's company, else the newest company, else 'basic'. */
    private static function resolvePlan(): string
    {
        try {
            $cid = DB::table('settings')->value('company_id');
            if ($cid) {
                $p = DB::table('companies')->where('id', $cid)->value('plan');
                if ($p) return $p;
            }
            $p = DB::table('companies')->whereNotNull('plan')->orderByDesc('id')->value('plan');
            return $p ?: 'basic';
        } catch (\Throwable $e) {
            return 'basic';
        }
    }

    /** The OneDrive backup folder the super-admin set for this shop (or null). */
    private static function cloudFolder(): ?string
    {
        try {
            $cid = DB::table('settings')->value('company_id');
            $f   = $cid ? DB::table('companies')->where('id', $cid)->value('onedrive_folder') : null;
            if (!$f) {
                $f = DB::table('companies')->whereNotNull('onedrive_folder')
                    ->where('onedrive_folder', '!=', '')->value('onedrive_folder');
            }
            $f = $f ? trim($f) : null;
            return $f ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Resolve the mysqldump binary: configured DUMP_PATH, else the bundled MariaDB one. */
    private static function dumpBinary(): string
    {
        $cfg = (string) config('database.dump_path', 'mysqldump');
        if ($cfg && $cfg !== 'mysqldump' && is_file($cfg)) return $cfg;

        // Desktop: mysqldump.exe lives beside the bundled mysqld (…\ElitePOS\mariadb\bin\).
        $bundled = dirname(base_path()) . DIRECTORY_SEPARATOR . 'mariadb'
                 . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'mysqldump.exe';
        if (is_file($bundled)) return $bundled;

        return $cfg ?: 'mysqldump';
    }

    /** Dump the active database to $path. Returns true if a non-empty file was written. */
    private static function dumpDatabase(string $path): bool
    {
        $conn = config('database.default');
        $u    = (string) config("database.connections.$conn.username");
        $pw   = (string) config("database.connections.$conn.password");
        $h    = (string) config("database.connections.$conn.host");
        $port = config("database.connections.$conn.port");
        $db   = (string) config("database.connections.$conn.database");
        $bin  = self::dumpBinary();

        $cmd = escapeshellarg($bin)
             . ' --user=' . escapeshellarg($u)
             . ' --password=' . escapeshellarg($pw)
             . ' --host=' . escapeshellarg($h)
             . ($port ? ' --port=' . escapeshellarg((string) $port) : '')
             . ' --single-transaction --skip-lock-tables --routines '
             . escapeshellarg($db)
             . ' > ' . escapeshellarg($path);

        $out = null; $rv = null;
        @exec($cmd, $out, $rv);

        return is_file($path) && filesize($path) > 0;
    }

    /** Delete backup-*.sql files in $dir whose mtime is older than $days. */
    private static function purge(string $dir, int $days): void
    {
        if ($days <= 0 || !is_dir($dir)) return;
        $cutoff = time() - ($days * 86400);
        foreach (glob(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'backup-*.sql') ?: [] as $f) {
            if (@filemtime($f) < $cutoff) @unlink($f);
        }
    }
}
