<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;

/**
 * Retention purge for server-stored invoice PDF copies — the private files written under
 * storage/app/sale_invoices/<company>/sale-<id>.pdf when a cashier opens the "View invoice"
 * preview. Files older than RETENTION_DAYS are deleted. The invoice always re-generates from the
 * sale on demand, so deleting an old copy loses nothing — it just keeps the server's disk flat.
 *
 * Invoked two ways:
 *  - opportunistically when the Sales list loads (see runOncePerDay) — because the Hostinger
 *    scheduler cron is empty, a scheduled command would not fire on its own;
 *  - via the `invoices:purge` artisan command (daily schedule), for when a cron is added.
 */
class SaleInvoicePurge
{
    const RETENTION_DAYS = 30;
    const DEBOUNCE_KEY   = 'sale_invoice_purge_last_run';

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
     * Delete every stored invoice copy older than $days. Returns the number of files removed.
     * Safe to call repeatedly; never throws.
     */
    public static function run(int $days = self::RETENTION_DAYS): int
    {
        $days    = max(1, $days);
        $base    = storage_path('app/sale_invoices');
        $removed = 0;

        if (!is_dir($base)) {
            return 0;
        }

        $cutoff = time() - ($days * 86400);
        // sale_invoices/<company>/sale-<id>.pdf
        foreach (glob($base . '/*/sale-*.pdf') ?: [] as $file) {
            if (is_file($file) && @filemtime($file) < $cutoff) {
                if (@unlink($file)) { $removed++; }
            }
        }

        return $removed;
    }
}
