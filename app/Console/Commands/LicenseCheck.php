<?php

namespace App\Console\Commands;

use App\Support\DesktopLicense;
use Illuminate\Console\Command;

/**
 * Refresh this desktop install's license state from the cloud (desktop-only).
 *
 * Run at boot by launch.bat right next to `sync:verify-token`, and harmless to run anytime. It picks
 * up a super-admin block/unblock and whether licensing is required, caching the result to
 * license.json so the EnsureDesktopDb gate + sync status reflect it immediately. No-op on the cloud.
 */
class LicenseCheck extends Command
{
    protected $signature = 'license:check';
    protected $description = 'Refresh the desktop install\'s license/activation state from the cloud.';

    public function handle(): int
    {
        if (!DesktopLicense::isDesktop()) {
            return self::SUCCESS; // cloud / dev — nothing to check
        }

        $res = DesktopLicense::check();
        $this->info('license status: ' . ($res['status'] ?? 'unknown'));

        return self::SUCCESS;
    }
}
