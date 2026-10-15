<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;
use DB;

/**
 * Retention purge for credit "proof" attachments (uploaded slips + auto-generated invoice/receipt
 * PDFs). Rows in `credit_attachments` older than RETENTION_DAYS are deleted together with their
 * file under public/images/credit_proofs/.
 *
 * Covers ALL attachment types (uploaded proofs + auto invoices + payment receipts) and ALL
 * companies — it is a retention policy, so it runs on the raw table (no tenant global scope).
 *
 * Invoked two ways:
 *  - opportunistically when Credit History loads (see runOncePerDay) — because the Hostinger
 *    scheduler cron is empty, a scheduled command would not fire on its own;
 *  - via the `credit:purge-proofs` artisan command (daily schedule), for when a cron is added.
 */
class CreditProofPurge
{
    const PROOF_DIR       = '/images/credit_proofs';
    const RETENTION_DAYS  = 30;
    const DEBOUNCE_KEY    = 'credit_proof_purge_last_run';

    /**
     * Run the purge at most once per calendar day (cheap for the per-request opportunistic hook).
     * Never throws — a failed purge must never break the page that triggered it.
     */
    public static function runOncePerDay(): void
    {
        try {
            // Cache::add is atomic: returns true only if the key was absent, so exactly one
            // request per day actually runs the delete.
            if (Cache::add(self::DEBOUNCE_KEY, 1, Carbon::now()->addDay())) {
                self::run();
            }
        } catch (\Throwable $e) {
            // swallow — opportunistic cleanup must not surface to the user
        }
    }

    /**
     * Delete every credit attachment older than RETENTION_DAYS (row + file). Returns the number
     * of rows removed. Safe to call repeatedly.
     */
    public static function run(int $days = self::RETENTION_DAYS): int
    {
        $cutoff  = Carbon::now()->subDays($days);
        $removed = 0;

        DB::table('credit_attachments')
            ->where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->select('id', 'file_path')
            ->chunkById(500, function ($rows) use (&$removed) {
                $ids = [];
                foreach ($rows as $r) {
                    if (!empty($r->file_path)) {
                        $fp = public_path(self::PROOF_DIR . '/' . $r->file_path);
                        if (is_file($fp)) {
                            @unlink($fp);
                        }
                    }
                    $ids[] = $r->id;
                }
                if ($ids) {
                    DB::table('credit_attachments')->whereIn('id', $ids)->delete();
                    $removed += count($ids);
                }
            });

        return $removed;
    }
}
