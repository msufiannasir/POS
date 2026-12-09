<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Delete server-stored invoice PDF copies older than the retention window (default 30 days).
 * These are the private copies written under storage/app/sale_invoices/<company>/sale-<id>.pdf
 * when a cashier opens the Quick Sale "View invoice" preview. The invoice can always be
 * re-generated from the sale, so deleting an old copy loses nothing.
 *
 * Scheduled daily (see App\Console\Kernel).
 *
 *   php artisan invoices:purge [--days=30]
 */
class SaleInvoicesPurge extends Command
{
    protected $signature = 'invoices:purge {--days= : Override the retention window in days (default 30)}';

    protected $description = 'Delete stored invoice PDF copies older than the retention window.';

    const RETENTION_DAYS = \App\Support\SaleInvoicePurge::RETENTION_DAYS;

    public function handle()
    {
        $days = $this->option('days') !== null ? max(1, (int) $this->option('days')) : self::RETENTION_DAYS;

        // Delegate to the shared support class (also used by the opportunistic once/day hook on the
        // Sales list, since the Hostinger scheduler cron is empty).
        $removed = \App\Support\SaleInvoicePurge::run($days);

        $this->info("invoices:purge — removed {$removed} stored invoice copy(ies) older than {$days} day(s).");

        return 0;
    }
}
