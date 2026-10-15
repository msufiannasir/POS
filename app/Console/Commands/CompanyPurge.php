<?php

namespace App\Console\Commands;

use App\Services\SitePurger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * CLI wrapper for the permanent site purge (same SitePurger service as the super-admin
 * ?mode=hard endpoint). Destructive + irreversible, so it refuses to run unless the exact
 * company name is supplied via --confirm (or --force is given explicitly).
 *
 *   php artisan company:purge 17 --confirm="E2E Test Shop"
 */
class CompanyPurge extends Command
{
    protected $signature = 'company:purge {company : Company id}
        {--confirm= : Type the EXACT company name to authorise the purge}
        {--force : Skip the typed-name check (use with care)}';

    protected $description = 'Permanently purge a company and ALL its data (backs up first, fail-closed).';

    public function handle(SitePurger $purger): int
    {
        $id = (int) $this->argument('company');
        $company = DB::table('companies')->where('id', $id)->first();
        if (!$company) {
            $this->error("Company {$id} not found.");
            return self::FAILURE;
        }

        if (!$this->option('force')) {
            $confirm = (string) $this->option('confirm');
            if ($confirm === '' || !hash_equals((string) $company->name, $confirm)) {
                $this->error("Refusing to purge: --confirm must exactly match the site name \"{$company->name}\" (or pass --force).");
                return self::FAILURE;
            }
        }

        $this->warn("Purging \"{$company->name}\" (id {$id}) — this is permanent.");
        try {
            $result = $purger->purge($id);
        } catch (\Throwable $e) {
            $this->error('Purge failed: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info("Backup written: {$result['backup_path']}");
        $this->info("Purged \"{$result['company_name']}\" — {$result['total_rows']} rows removed across " . count($result['row_counts']) . ' tables.');
        return self::SUCCESS;
    }
}
