<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Support\PlanFeatures;
use App\Support\Plans;
use Illuminate\Console\Command;

/**
 * Enforce plan→feature gating across shops: for each company, re-apply its CURRENT plan's feature
 * preset (enable the plan's features, disable the rest). Use this to bring shops created before plan
 * gating existed — or any shop whose feature toggles drifted — back in line with their plan.
 *
 *   php artisan plans:resync-features                 (all shops)
 *   php artisan plans:resync-features --company=19    (one shop)
 *   php artisan plans:resync-features --dry-run       (show what would change, change nothing)
 */
class ResyncPlanFeatures extends Command
{
    protected $signature = 'plans:resync-features {--company= : Only this company id} {--dry-run : List shops, apply nothing}';

    protected $description = 'Re-apply each shop\'s current plan feature preset (plan→feature gating).';

    public function handle(): int
    {
        $q = Company::withoutGlobalScopes()->whereNull('deleted_at');
        if ($one = $this->option('company')) {
            $q->where('id', (int) $one);
        }
        $companies = $q->get(['id', 'name', 'plan']);

        if ($companies->isEmpty()) {
            $this->warn('No matching shops found.');
            return self::SUCCESS;
        }

        $dry = (bool) $this->option('dry-run');
        $done = 0;
        foreach ($companies as $c) {
            $plan = $c->plan ?: 'basic';
            if (!Plans::get($plan)) { $plan = 'basic'; }
            if ($dry) {
                $this->line("  would re-sync  {$c->name} (#{$c->id}) → {$plan}");
                continue;
            }
            PlanFeatures::seed((int) $c->id, $plan);
            $this->info("re-synced  {$c->name} (#{$c->id}) → {$plan}");
            $done++;
        }

        $this->line($dry ? "Dry run: {$companies->count()} shop(s) would be re-synced." : "Done. Re-synced {$done} shop(s).");
        return self::SUCCESS;
    }
}
