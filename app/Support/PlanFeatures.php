<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Applies a plan's feature preset to a company: writes a DISABLED company_features row
 * (scope=superadmin) for every catalogue feature the plan does NOT include. Only the
 * super-admin's own rows are rewritten, so manual Feature-Control toggles compose on top.
 * Shared by company create / change-plan and the Plans manager (re-apply on edit).
 */
class PlanFeatures
{
    public static function seed(int $companyId, string $planKey): void
    {
        $def = Plans::get($planKey);
        if (!$def) $def = Plans::get('basic');
        if (!$def) return;

        $catalog = array_keys(config('features', []));
        $granted = ($def['features'] ?? []) === '*'
            ? $catalog
            : array_values(array_intersect($catalog, (array) ($def['features'] ?? [])));
        $disabled = array_values(array_diff($catalog, $granted));

        DB::transaction(function () use ($companyId, $disabled) {
            DB::table('company_features')->where('company_id', $companyId)->where('scope', 'superadmin')->delete();
            if (!empty($disabled)) {
                $now  = now();
                $rows = array_map(fn ($k) => [
                    'company_id' => $companyId,
                    'feature'    => $k,
                    'scope'      => 'superadmin',
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $disabled);
                DB::table('company_features')->insert($rows);
            }
        });
    }
}
