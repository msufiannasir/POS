<?php

namespace App\Support;

use App\Models\SubscriptionPlan;
use Illuminate\Support\Facades\Schema;

/**
 * Single access point for subscription plan definitions. Reads the database-backed plans
 * (super-admin "Plans" manager) and returns them in the SAME shape config/plans.php used, so
 * every existing consumer keeps working. Falls back to config when the table is missing/empty
 * (e.g. before the migration runs). Cached per request.
 */
class Plans
{
    protected static ?array $cache = null;

    /** All plans keyed by plan key (same shape as config('plans.plans')). */
    public static function all(): array
    {
        if (self::$cache !== null) return self::$cache;

        try {
            if (Schema::hasTable('subscription_plans')) {
                $rows = SubscriptionPlan::query()->where('is_active', true)->orderBy('sort_order')->get();
                if ($rows->count()) {
                    $out = [];
                    foreach ($rows as $p) $out[$p->key] = $p->toConfigArray();
                    return self::$cache = $out;
                }
            }
        } catch (\Throwable $e) { /* fall through to config */ }

        return self::$cache = (array) config('plans.plans', []);
    }

    /** A single plan definition (or [] if unknown). */
    public static function get(string $key): array
    {
        $all = self::all();
        return $all[$key] ?? [];
    }

    /** Valid plan keys (for validation `in:` rules). */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /** Clear the per-request cache after a write. */
    public static function forget(): void
    {
        self::$cache = null;
    }
}
