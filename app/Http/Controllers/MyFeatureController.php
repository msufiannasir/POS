<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Role;
use App\Support\Tenant;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class MyFeatureController extends BaseController
{
    // Only an owner/admin with system-settings access may change the shop's features.
    private function guard(Request $request)
    {
        $role = $request->user('api') ? $request->user('api')->roles()->first() : null;
        $ok = $role && Role::findOrFail($role->id)->inRole('setting_system');
        abort_unless($ok, 403, 'You do not have permission to change feature access.');
    }

    //------------- Feature access for the CURRENT shop (owner self-service) -------------\\
    public function features(Request $request)
    {
        $this->guard($request);

        $companyId = Tenant::id();

        $saDisabled    = $this->disabledByScope($companyId, 'superadmin');  // locked by provider
        $ownerDisabled = $this->disabledByScope($companyId, 'owner');       // hidden by the shop

        $features = [];
        foreach (config('features', []) as $key => $def) {
            $locked = in_array($key, $saDisabled, true);
            $features[] = [
                'key'     => $key,
                'label'   => $def['label'] ?? $key,
                'locked'  => $locked,   // provider turned it off — owner can't enable
                'enabled' => !$locked && !in_array($key, $ownerDisabled, true),
            ];
        }

        return response()->json(['features' => $features]);
    }

    //------------- Save the shop's own (owner-scope) OFF set -------------\\
    public function saveFeatures(Request $request)
    {
        $this->guard($request);

        $companyId = Tenant::id();
        $catalog   = array_keys(config('features', []));
        $saDisabled = $this->disabledByScope($companyId, 'superadmin');

        // Owner may only turn OFF features that exist and are not provider-locked.
        $disabled = collect($request->input('disabled', []))
            ->filter(function ($k) use ($catalog, $saDisabled) {
                return in_array($k, $catalog, true) && !in_array($k, $saDisabled, true);
            })
            ->unique()->values();

        DB::transaction(function () use ($companyId, $disabled) {
            DB::table('company_features')->where('company_id', $companyId)->where('scope', 'owner')->delete();
            if ($disabled->isNotEmpty()) {
                $now  = now();
                $rows = $disabled->map(function ($k) use ($companyId, $now) {
                    return ['company_id' => $companyId, 'feature' => $k, 'scope' => 'owner', 'created_at' => $now, 'updated_at' => $now];
                })->all();
                DB::table('company_features')->insert($rows);
            }
        });

        return response()->json(['success' => true, 'message' => 'Feature access updated.', 'disabled' => $disabled]);
    }

    private function disabledByScope($companyId, $scope)
    {
        return DB::table('company_features')
            ->where('company_id', $companyId)->where('scope', $scope)
            ->pluck('feature')->all();
    }
}
