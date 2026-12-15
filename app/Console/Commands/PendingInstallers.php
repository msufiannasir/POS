<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Print the cloud company ids that do NOT yet have a ready desktop installer (active shops only),
 * one id per line. The Windows build-agent (deploy/desktop/build-agent.ps1) reads this list over
 * SSH and runs `site:publish-installer {id}` for each — so a newly-created shop automatically gets
 * a downloadable installer with no manual build step.
 *
 * "Ready" = full/{id}/status.json state == 'ready' AND the referenced .exe actually exists.
 * Read-only; safe to run on the live Linux server (it does not build anything itself).
 */
class PendingInstallers extends Command
{
    protected $signature = 'site:pending-installers {--all : list every active shop, even ones already built}';
    protected $description = 'List company ids whose desktop installer still needs to be built on Windows';

    public function handle(): int
    {
        $ids = DB::table('companies')->whereNull('deleted_at')->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            if ($this->option('all') || !$this->isReady((int) $id)) {
                // Only the bare id on its own line, so the build-agent can parse it cleanly.
                $this->line((string) $id);
            }
        }

        return self::SUCCESS;
    }

    private function isReady(int $id): bool
    {
        $statusFile = storage_path("app/desktop/full/{$id}/status.json");
        if (!is_file($statusFile)) {
            return false;
        }
        $j = json_decode((string) @file_get_contents($statusFile), true);
        if (!is_array($j) || ($j['state'] ?? '') !== 'ready') {
            return false;
        }
        $exe = (string) ($j['file'] ?? '');
        return $exe !== '' && is_file(storage_path("app/desktop/full/{$id}/{$exe}"));
    }
}
