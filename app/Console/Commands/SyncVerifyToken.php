<?php

namespace App\Console\Commands;

use App\Support\SyncToken;
use Illuminate\Console\Command;

/**
 * Verify this desktop install's CLOUD_SYNC_TOKEN matches its own company, so a crossed /
 * stranded token (another site's token left behind by a reinstall or direct re-seed) is
 * caught up front instead of silently failing every push.
 *
 * Run at launch (launch.bat) and available manually. Prints a clear diagnosis and exits
 * non-zero on mismatch. When the token is healthy it also revives any outbox rows that had
 * previously died from a crossed-token rejection, so they re-push on their own.
 *
 * No-op on the cloud (SYNC_ROLE != desktop).
 */
class SyncVerifyToken extends Command
{
    protected $signature = 'sync:verify-token';
    protected $description = 'Check the desktop cloud-sync token belongs to this install\'s own company.';

    public function handle(): int
    {
        if (config('sync.role') !== 'desktop') {
            $this->info('Not a desktop install — no sync token to verify.');
            return self::SUCCESS;
        }

        $h = SyncToken::health();

        if ($h['ok']) {
            $revived = SyncToken::reviveCrossedTokenFailures();
            $this->info('Sync token OK — authenticates as user #' . ($h['sub'] ?? '?') . ' (company #' . ($h['token_company'] ?? '?') . ').');
            if ($revived > 0) {
                $this->info("Revived {$revived} sale(s) that had failed under the previous wrong token — they will re-push.");
            }
            return self::SUCCESS;
        }

        $this->error('SYNC TOKEN PROBLEM: ' . $h['reason']);
        $this->warn('Sales will not reach the cloud until this is fixed. Re-download this site\'s Data pack, or contact your administrator to re-issue the token.');
        return self::FAILURE;
    }
}
