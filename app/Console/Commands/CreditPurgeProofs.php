<?php

namespace App\Console\Commands;

use App\Support\CreditProofPurge;
use Illuminate\Console\Command;

/**
 * Delete credit "proof" attachments older than the retention window (default 30 days) — the
 * DB row plus its file under public/images/credit_proofs/. Covers uploaded proofs and the
 * auto-generated invoice/receipt PDFs, across all companies.
 *
 * Scheduled daily (see App\Console\Kernel) for when a cron is wired; the Credit History page
 * also triggers this opportunistically once per day because the Hostinger cron is empty.
 *
 *   php artisan credit:purge-proofs [--days=30]
 */
class CreditPurgeProofs extends Command
{
    protected $signature = 'credit:purge-proofs {--days= : Override the retention window in days (default 30)}';

    protected $description = 'Delete credit proof attachments older than the retention window (row + file).';

    public function handle()
    {
        $days    = $this->option('days') !== null ? max(1, (int) $this->option('days')) : CreditProofPurge::RETENTION_DAYS;
        $removed = CreditProofPurge::run($days);

        $this->info("credit:purge-proofs — removed {$removed} attachment(s) older than {$days} day(s).");

        return 0;
    }
}
