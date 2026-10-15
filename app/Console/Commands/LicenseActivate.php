<?php

namespace App\Console\Commands;

use App\Support\DesktopLicense;
use Illuminate\Console\Command;

/**
 * Activate THIS computer against the cloud using a license key (desktop installs only).
 *
 * Run by the Inno installer right after the files are laid down, so a brand-new install is already
 * activated and then runs fully offline (no second online step). Reuses DesktopLicense::activate,
 * so it binds the app's real device fingerprint + writes license.json exactly like the in-app flow.
 *
 * Exit codes (the installer branches on these):
 *   0 = activated (or licensing not required for this site)
 *   2 = offline — could not reach the activation server
 *   3 = invalid key for this site
 *   4 = key is blocked
 *   5 = key already in use on another computer
 *   1 = other error
 */
class LicenseActivate extends Command
{
    protected $signature = 'license:activate {key : The activation key}';
    protected $description = 'Activate this computer with a license key (desktop installs only).';

    public function handle(): int
    {
        if (!DesktopLicense::isDesktop()) {
            $this->info('Not a desktop install — nothing to activate.');
            return 0;
        }

        $res = DesktopLicense::activate((string) $this->argument('key'));
        $status = (string) ($res['status'] ?? 'error');
        $this->line(($res['message'] ?? $status));

        if (($res['ok'] ?? false) === true) {
            return 0;
        }
        return match ($status) {
            'offline' => 2,
            'invalid' => 3,
            'blocked' => 4,
            'in_use'  => 5,
            default   => 1,
        };
    }
}
