<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\SubscriptionPlan;
use App\Support\PlanFeatures;
use App\Support\Plans;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Super-admin "Plans" manager — database-backed subscription plans that drive the Create-Site
 * wizard and the Renew / change-plan modal. Guarded by the super_admin middleware.
 */
class PlanController extends Controller
{
    /** All plans (for the manager page) + the feature catalogue for the checklist. */
    public function index()
    {
        $plans = SubscriptionPlan::orderBy('sort_order')->get()->map(fn ($p) => $this->present($p));
        $features = collect(config('features', []))
            ->map(fn ($f, $k) => ['key' => $k, 'label' => $f['label'] ?? $k])
            ->values();
        return response()->json([
            'plans'          => $plans,
            'feature_catalog'=> $features,
            'backup_modes'   => [
                ['value' => 'local_manual',      'label' => 'Manual local backups only'],
                ['value' => 'local_auto_cloud',  'label' => 'Daily local backup + cloud'],
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validatePlan($request, null);
        $data['key'] = $data['key'] ?: Str::slug($data['name']);
        abort_if(SubscriptionPlan::where('key', $data['key'])->exists(), 422, 'A plan with that key already exists.');
        $data['sort_order'] = (int) (SubscriptionPlan::max('sort_order') + 1);

        $plan = SubscriptionPlan::create($this->fill($data));
        if ($plan->is_popular) $this->clearOtherPopular($plan->id);
        Plans::forget();

        \App\Models\ActivityLog::record('plan.create', 'Created plan ' . $plan->name . ' (' . $plan->key . ')', 'plan', $plan->id, true);
        return response()->json(['message' => 'Plan created', 'plan' => $this->present($plan->refresh())]);
    }

    public function update(Request $request, $id)
    {
        $plan = SubscriptionPlan::findOrFail($id);
        $data = $this->validatePlan($request, $plan->id);

        $plan->fill($this->fill($data, $plan->key));   // key is immutable on update
        $plan->save();
        if ($plan->is_popular) $this->clearOtherPopular($plan->id);
        Plans::forget();

        // Re-apply this plan's feature preset to EVERY shop currently on it (super-admin's choice:
        // edits take effect immediately across all shops on the plan).
        $affected = Company::withoutGlobalScopes()->where('plan', $plan->key)->pluck('id');
        foreach ($affected as $cid) PlanFeatures::seed((int) $cid, $plan->key);

        \App\Models\ActivityLog::record('plan.update',
            'Updated plan ' . $plan->name . ' (' . $plan->key . ') — re-applied to ' . $affected->count() . ' shop(s)',
            'plan', $plan->id, true);

        return response()->json([
            'message' => 'Plan saved' . ($affected->count() ? ' and applied to ' . $affected->count() . ' shop(s)' : ''),
            'plan'    => $this->present($plan->refresh()),
        ]);
    }

    public function destroy($id)
    {
        $plan = SubscriptionPlan::findOrFail($id);
        abort_if($plan->key === 'basic', 422, 'The Basic plan cannot be deleted (it is the free fallback).');
        $inUse = Company::withoutGlobalScopes()->where('plan', $plan->key)->count();
        abort_if($inUse > 0, 422, "This plan is used by {$inUse} shop(s). Move them to another plan first.");

        $name = $plan->name;
        $plan->delete();
        Plans::forget();
        \App\Models\ActivityLog::record('plan.delete', 'Deleted plan ' . $name, 'plan', $id, true);
        return response()->json(['message' => 'Plan deleted']);
    }

    // ---- helpers ----

    private function validatePlan(Request $request, ?int $ignoreId): array
    {
        return $request->validate([
            'key'                  => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9_-]+$/'],
            'name'                 => ['required', 'string', 'max:60'],
            'tagline'              => ['nullable', 'string', 'max:255'],
            'price_label'          => ['nullable', 'string', 'max:40'],
            'price_monthly'        => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'price_monthly_usd'    => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'billing_period'       => ['nullable', 'in:monthly,yearly'],
            'currency'             => ['nullable', 'string', 'max:8'],
            'seat_limit'           => ['nullable', 'integer', 'min:1', 'max:100000'],
            'storage_gb'           => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'backup_mode'          => ['nullable', 'string', 'max:40'],
            'cloud_retention_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'all_features'         => ['nullable', 'boolean'],
            'features'             => ['nullable', 'array'],
            'features.*'           => ['string'],
            'included'             => ['nullable', 'array'],
            'included.*'           => ['string', 'max:120'],
            'excluded'             => ['nullable', 'array'],
            'excluded.*'           => ['string', 'max:120'],
            'is_popular'           => ['nullable', 'boolean'],
        ]);
    }

    /** Map validated input to column values (key only set on create). */
    private function fill(array $data, ?string $keepKey = null): array
    {
        $catalog = array_keys(config('features', []));
        $backupMode = $data['backup_mode'] ?? 'local_manual';
        $out = [
            'name'                 => $data['name'],
            'tagline'              => $data['tagline'] ?? null,
            'price_label'          => $data['price_label'] ?? null,
            'price_monthly'        => (int) ($data['price_monthly'] ?? 0),
            'price_monthly_usd'    => (int) ($data['price_monthly_usd'] ?? 0),
            'currency'             => $data['currency'] ?? 'PKR',
            'seat_limit'           => (int) ($data['seat_limit'] ?? 1),
            'storage_gb'           => (int) ($data['storage_gb'] ?? 5),
            'backup_mode'          => $backupMode,
            'daily_local_backup'   => $backupMode !== 'local_manual',
            'cloud_backup'         => $backupMode === 'local_auto_cloud',
            'cloud_retention_days' => $data['cloud_retention_days'] ?? null,
            'all_features'         => !empty($data['all_features']),
            'features'             => array_values(array_intersect($catalog, (array) ($data['features'] ?? []))),
            'included'             => array_values((array) ($data['included'] ?? [])),
            'excluded'             => array_values((array) ($data['excluded'] ?? [])),
            'is_popular'           => !empty($data['is_popular']),
            'is_active'            => true,
        ];
        // billing_period remembers how the price was entered (monthly vs yearly); price_monthly stays
        // the normalized per-month rate. Only written when the column exists (guarded pre-migration).
        if (\Illuminate\Support\Facades\Schema::hasColumn('subscription_plans', 'billing_period')) {
            $out['billing_period'] = in_array($data['billing_period'] ?? 'monthly', ['monthly', 'yearly'], true)
                ? ($data['billing_period'] ?? 'monthly') : 'monthly';
        }
        if ($keepKey === null && !empty($data['key'])) $out['key'] = $data['key'];
        return $out;
    }

    private function clearOtherPopular(int $exceptId): void
    {
        SubscriptionPlan::where('id', '!=', $exceptId)->where('is_popular', true)->update(['is_popular' => false]);
    }

    private function present(SubscriptionPlan $p): array
    {
        return [
            'id' => $p->id, 'key' => $p->key, 'name' => $p->name, 'tagline' => $p->tagline,
            'price_label' => $p->price_label, 'price_monthly' => $p->price_monthly, 'price_monthly_usd' => $p->price_monthly_usd,
            'billing_period' => $p->billing_period ?? 'monthly',
            'currency' => $p->currency, 'seat_limit' => $p->seat_limit, 'storage_gb' => $p->storage_gb,
            'backup_mode' => $p->backup_mode, 'cloud_retention_days' => $p->cloud_retention_days,
            'all_features' => (bool) $p->all_features, 'features' => array_values((array) $p->features),
            'included' => array_values((array) $p->included), 'excluded' => array_values((array) $p->excluded),
            'is_popular' => (bool) $p->is_popular, 'sort_order' => $p->sort_order,
            'shops_on_plan' => Company::withoutGlobalScopes()->where('plan', $p->key)->count(),
        ];
    }
}
