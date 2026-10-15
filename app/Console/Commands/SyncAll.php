<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * MULTI-SITE sync — push+pull EVERY installed site, not just the active one.
 *
 * A desktop PC can host several sites (one DB per site on the bundled MariaDB; see
 * site:install-pack / site:switch). The plain sync:push / sync:pull only ever act on the
 * ACTIVE site (the one whose env is live in www/.env). This command iterates every site
 * registered under %APPDATA%\ElitePOS\sites\*.env and runs a full push+pull for each,
 * pointing the DB connection + sync credentials at that site in turn — so all sites sync
 * regardless of which one is currently open in the app.
 *
 * It only RECONFIGURES in-process (config() + DB::reconnect); it never touches www/.env or
 * current_site.txt, so the running app's active site is unaffected. Each site is validated
 * by the same SyncToken guard (token ↔ that site's own DB), so a wrong/absent token on one
 * site is skipped with a clear line and never blocks the others.
 *
 * Desktop-only. On the cloud (role !== desktop) it is a no-op.
 */
class SyncAll extends Command
{
    protected $signature = 'sync:all {--no-pull : Push only (skip pulling master data)}';
    protected $description = 'Push + pull ALL installed sites on this desktop PC (multi-site sync).';

    public function handle(): int
    {
        if (config('sync.role') !== 'desktop') {
            $this->warn('sync:all only runs on desktop installs (SYNC_ROLE=desktop). Nothing to do.');
            return self::SUCCESS;
        }

        // Remember the active connection so we can restore it when we're done.
        $origDb = (string) config('database.connections.' . config('database.default') . '.database');

        $sites = $this->sites();
        if (empty($sites)) {
            // No per-site registry (a plain single-site install) → just sync the active site.
            $this->line('No multi-site registry found — syncing the active site only.');
            return $this->runOne('(active)', null);
        }

        $this->info('Syncing ' . count($sites) . ' site(s)…');
        foreach ($sites as $slug => $env) {
            $this->runOne($slug, $env);
        }

        // Restore the active DB connection.
        $this->pointAt(['DB_DATABASE' => $origDb]);
        return self::SUCCESS;
    }

    /** Run push (+pull) for one site. $env=null means "use the already-active config". */
    private function runOne(string $slug, ?array $env): int
    {
        $this->line('');
        $this->info("── site: {$slug} ──");

        if ($env !== null) {
            $base  = trim((string) ($env['CLOUD_SYNC_BASE_URL'] ?? ''));
            $token = trim((string) ($env['CLOUD_SYNC_TOKEN'] ?? ''));
            if ($base === '' || $token === '') {
                $this->warn('  sync disabled for this site (no cloud URL/token) — skipped.');
                return self::SUCCESS;
            }
            $this->pointAt($env);
        }

        try {
            Artisan::call('sync:push', [], $this->getOutput());
            if (!$this->option('no-pull')) {
                Artisan::call('sync:pull', [], $this->getOutput());
            }
        } catch (\Throwable $e) {
            $this->error('  ' . $slug . ': ' . $e->getMessage());
        }

        return self::SUCCESS;
    }

    /** Point the in-process config + default DB connection at a site's env (does NOT touch files). */
    private function pointAt(array $env): void
    {
        $conn = config('database.default');
        if (!empty($env['DB_DATABASE'])) {
            config(['database.connections.' . $conn . '.database' => $env['DB_DATABASE']]);
        }
        // Each site now has its OWN port (per-site installers), so point the connection at this
        // site's port too — otherwise we'd query the wrong site's database (or none).
        if (!empty($env['DB_PORT'])) {
            config(['database.connections.' . $conn . '.port' => $env['DB_PORT']]);
        }
        config([
            'sync.role'     => 'desktop',
            'sync.base_url' => $env['CLOUD_SYNC_BASE_URL'] ?? config('sync.base_url'),
            'sync.token'    => $env['CLOUD_SYNC_TOKEN'] ?? config('sync.token'),
        ]);
        DB::purge($conn);
        DB::reconnect($conn);
    }

    /** @return array<string,array<string,string>> slug => env map, from %APPDATA%\ElitePOS\sites\*.env */
    private function sites(): array
    {
        $root = rtrim((string) getenv('APPDATA'), '\\/') . DIRECTORY_SEPARATOR . 'ElitePOS' . DIRECTORY_SEPARATOR . 'sites';
        $out = [];
        foreach ((array) glob($root . DIRECTORY_SEPARATOR . '*.env') as $file) {
            $out[basename($file, '.env')] = $this->parseEnv($file);
        }
        return $out;
    }

    private function parseEnv(string $file): array
    {
        $env = [];
        foreach ((array) @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $env[trim($k)] = trim(trim($v), '"\'');
        }
        return $env;
    }
}
