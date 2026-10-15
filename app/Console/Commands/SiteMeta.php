<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Print ONE company's build metadata as JSON on stdout — slug, licensing flag, and the
 * desktop DB port — so a Windows build box can build a PROD-pointed installer without a
 * local copy of that company (local and cloud company IDs differ). Captured over SSH:
 *   META=$(php artisan site:meta 17 -q)
 */
class SiteMeta extends Command
{
    protected $signature = 'site:meta {company : Company id}';
    protected $description = 'Print a company\'s installer metadata (slug, require_activation, db port) as JSON.';

    public function handle(): int
    {
        $id = (int) $this->argument('company');
        $co = DB::table('companies')->where('id', $id)->first();
        if (!$co) {
            fwrite(STDERR, "Company {$id} not found.\n");
            return self::FAILURE;
        }

        $slug = preg_replace('/[^a-z0-9\-]/i', '', (string) ($co->slug ?? '')) ?: ('site' . $id);

        // RAW JSON only, via STDOUT so it survives -q (quiet).
        fwrite(STDOUT, json_encode([
            'id'                 => $id,
            'slug'               => $slug,
            'require_activation' => (int) ($co->require_activation ?? 0),
            'desktop_db_port'    => (int) ($co->desktop_db_port ?? 0),
        ]) . PHP_EOL);

        return self::SUCCESS;
    }
}
