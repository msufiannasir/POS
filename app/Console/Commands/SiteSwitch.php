<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * SWITCH SITE — run more than one shop (e.g. trader + trader2) on ONE desktop PC.
 *
 * Each installed site keeps its OWN database on the bundled MariaDB and its own .env snapshot
 * under %APPDATA%\ElitePOS\sites\<slug>.env (DB name + sync token + cloud url). The ACTIVE site
 * is whichever env is currently copied into www\.env; `%APPDATA%\ElitePOS\current_site.txt`
 * records its slug. Switching = copy that site's env into www\.env and clear config — no data is
 * ever wiped (each site's DB is untouched), so local sales on every site are preserved.
 *
 *   php artisan site:switch            → list installed sites (★ = active)
 *   php artisan site:switch trader2    → make trader2 the active site
 *
 * Desktop-only (SYNC_ROLE=desktop). The app must be reloaded/reopened after a switch.
 */
class SiteSwitch extends Command
{
    protected $signature = 'site:switch {slug? : The site slug to activate (omit to list)}';
    protected $description = 'Switch the active site on this desktop PC (multi-site support).';

    public function handle(): int
    {
        if (config('sync.role') !== 'desktop') {
            $this->error('site:switch only applies to a desktop install (SYNC_ROLE=desktop).');
            return self::FAILURE;
        }

        $root    = rtrim((string) getenv('APPDATA'), '\\/') . DIRECTORY_SEPARATOR . 'ElitePOS';
        $sitesDir = $root . DIRECTORY_SEPARATOR . 'sites';
        $currentFile = $root . DIRECTORY_SEPARATOR . 'current_site.txt';
        $wwwEnv  = base_path('.env');

        if (!is_dir($sitesDir)) {
            $this->error("No sites installed yet ({$sitesDir} missing). Install a site's Data pack first.");
            return self::FAILURE;
        }

        $sites = [];
        foreach (glob($sitesDir . DIRECTORY_SEPARATOR . '*.env') as $f) {
            $sites[basename($f, '.env')] = $f;
        }
        if (empty($sites)) {
            $this->error('No site envs found in ' . $sitesDir);
            return self::FAILURE;
        }

        $current = is_file($currentFile) ? trim((string) file_get_contents($currentFile)) : null;
        $slug    = $this->argument('slug');

        // No slug → list installed sites.
        if (empty($slug)) {
            $this->info('Installed sites on this PC:');
            foreach (array_keys($sites) as $s) {
                $this->line(($s === $current ? '  ★ ' : '    ') . $s . ($s === $current ? '   (active)' : ''));
            }
            $this->line('');
            $this->line('Switch with:  php artisan site:switch <slug>');
            return self::SUCCESS;
        }

        if (!isset($sites[$slug])) {
            $this->error("Unknown site '{$slug}'. Available: " . implode(', ', array_keys($sites)));
            return self::FAILURE;
        }
        if ($slug === $current) {
            $this->info("'{$slug}' is already the active site.");
            return self::SUCCESS;
        }

        // Snapshot the CURRENT active env back to its slot first (so any token refresh etc. the
        // live app wrote into www\.env is not lost when we switch away).
        if ($current && isset($sites[$current]) && is_file($wwwEnv)) {
            @copy($wwwEnv, $sites[$current]);
        }

        if (!@copy($sites[$slug], $wwwEnv)) {
            $this->error('Failed to activate ' . $slug . ' (could not write www\\.env).');
            return self::FAILURE;
        }
        @file_put_contents($currentFile, $slug);
        Artisan::call('config:clear');

        $this->info("Switched active site to '{$slug}'. Reload / reopen the app to use it.");
        return self::SUCCESS;
    }
}
