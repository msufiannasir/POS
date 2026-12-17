<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Support\BackupCrypto;
use App\Support\BackupEngine;
use App\Support\CompanyBackup;
use App\Support\OneDriveService;
use Illuminate\Console\Command;

/**
 * Cloud-side automatic OneDrive backup: for each shop whose policy enables OneDrive, export the
 * shop (pure-PHP), encrypt it, upload to its per-shop folder on the central M365 account, prune to
 * retention, and record the run in the company_backups health ledger.
 *
 * Fires from the Laravel scheduler (see Kernel) once the Hostinger cron is configured. Additive —
 * it never touches the existing local/hosting backup flows.
 *
 *   php artisan backups:onedrive-run            (all OneDrive-enabled shops)
 *   php artisan backups:onedrive-run --company=19
 */
class BackupToOneDrive extends Command
{
    protected $signature = 'backups:onedrive-run {--company= : Only this company id}';

    protected $description = 'Export, encrypt and upload each OneDrive-enabled shop\'s backup to the central OneDrive account.';

    public function handle(): int
    {
        if (!OneDriveService::isConnected()) {
            $this->warn('OneDrive is not connected — nothing to do. Connect it in the Backup panel.');
            return self::SUCCESS;
        }
        if (!BackupCrypto::isConfigured()) {
            $this->error('BACKUP_ENCRYPTION_KEY is not set — refusing to upload unencrypted backups.');
            return self::FAILURE;
        }

        $q = Company::withoutGlobalScopes()->whereNull('deleted_at');
        if ($one = $this->option('company')) {
            $q->where('id', (int) $one);
        } else {
            // Enabled = backup_mode contains "onedrive" (set by the panel's policy toggle).
            $q->where('backup_mode', 'like', '%onedrive%');
        }
        $companies = $q->get(['id', 'name', 'slug', 'backup_mode', 'onedrive_folder']);

        if ($companies->isEmpty()) {
            $this->info('No OneDrive-enabled shops found.');
            return self::SUCCESS;
        }

        $retention = (int) config('onedrive.retention', 14);
        $ok = 0; $fail = 0;

        foreach ($companies as $c) {
            $folder = $c->onedrive_folder ?: ($c->slug ?: ('company-' . $c->id));
            $name   = 'backup-' . ($c->slug ?: ('company-' . $c->id)) . '-' . now()->format('Y-m-d_His') . '.sql.enc';
            try {
                $sql  = CompanyBackup::sql((int) $c->id);
                $enc  = BackupCrypto::encrypt($sql);
                $item = OneDriveService::uploadBackup($enc, $folder, $name);
                OneDriveService::prune($folder, $retention);
                BackupEngine::recordResult((int) $c->id, 'onedrive', [
                    'status' => 'ok',
                    'size_mb'=> max(1, (int) ceil(strlen($enc) / (1024 * 1024))),
                    'file'   => $name,
                    'remote' => $item['webUrl'] ?? ($item['id'] ?? null),
                ]);
                $this->info("OK  {$c->name} -> {$folder}/{$name}");
                $ok++;
            } catch (\Throwable $e) {
                BackupEngine::recordResult((int) $c->id, 'onedrive', ['status' => 'error', 'reason' => $e->getMessage()]);
                $this->error("FAIL {$c->name}: " . $e->getMessage());
                $fail++;
            }
        }

        $this->line("Done. OK={$ok} FAILED={$fail}");
        return $fail > 0 ? self::FAILURE : self::SUCCESS;
    }
}
