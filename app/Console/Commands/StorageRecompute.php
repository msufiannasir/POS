<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Support\StorageMeter;

/**
 * Recompute each shop's storage usage snapshot (DB + uploaded files) and store it on
 * companies.storage_used_mb / storage_calculated_at. Cheap enough to run daily (scheduled in
 * Kernel) — the super-admin panel reads the snapshot, never a live scan.
 *
 *   php artisan storage:recompute            # all companies
 *   php artisan storage:recompute 19         # one company
 */
class StorageRecompute extends Command
{
    protected $signature = 'storage:recompute {company? : Company id (omit for all)}';
    protected $description = 'Recompute per-shop storage usage (DB + uploaded files) snapshots';

    public function handle(): int
    {
        $one = $this->argument('company');

        $ids = $one
            ? [(int) $one]
            : DB::table('companies')->whereNull('deleted_at')->orderBy('id')->pluck('id')->all();

        foreach ($ids as $id) {
            try {
                $mb = StorageMeter::recompute((int) $id);
                $this->line(sprintf('  company #%-4d  used = %s', $id, StorageMeter::human($mb)));
            } catch (\Throwable $e) {
                $this->warn(sprintf('  company #%-4d  FAILED: %s', $id, $e->getMessage()));
            }
        }

        $this->info('Storage snapshots updated for ' . count($ids) . ' company(ies).');
        return self::SUCCESS;
    }
}
