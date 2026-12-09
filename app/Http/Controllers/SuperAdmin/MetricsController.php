<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Support\Subscription;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

/**
 * Super-admin Overview + Subscriptions metrics (SaaS command center, Phase 4).
 *
 * Techsols POS has NO subscription payment gateway, so revenue is COMPUTED from the stored plan
 * prices (config/plans.php price_monthly) + each shop's plan/subscription state — not billed.
 * Counts (active/trial/expired) are real; MRR/ARR/ARPU are computed; gateway-only numbers
 * (failed payments, auto-charge) are returned as null/NA rather than faked.
 *
 * Cached ~15 min (the dashboard is a glance, not a live ticker).
 */
class MetricsController extends Controller
{
    public function overview(Request $request)
    {
        return response()->json(Cache::remember('superadmin.metrics.overview', 900, function () {
            $plans = config('plans.plans', []);
            $priceOf = fn ($plan) => (int) ($plans[$plan]['price_monthly'] ?? 0);

            $companies = Company::withoutGlobalScopes()->whereNull('deleted_at')
                ->get(['id', 'name', 'plan', 'is_active', 'is_trial', 'trial_ends_at', 'subscription_ends_at', 'created_at']);

            $active = $trial = $expired = $suspended = $paying = 0;
            $mrr = 0;
            $mrrByPlan = [];

            foreach ($companies as $c) {
                if (!$c->is_active) { $suspended++; continue; }
                $state = Subscription::state($c);
                if ($state === 'expired') { $expired++; continue; }
                if ($state === 'trial')   { $trial++; continue; }

                // active or grace or none → a live shop; count paid MRR for non-free plans.
                $active++;
                $price = $priceOf($c->plan ?: 'basic');
                if ($price > 0) {
                    $paying++;
                    $mrr += $price;
                    $mrrByPlan[$c->plan] = ($mrrByPlan[$c->plan] ?? 0) + $price;
                }
            }

            $arr  = $mrr * 12;
            $arpu = $paying > 0 ? round($mrr / $paying, 2) : 0;

            return [
                'cards' => [
                    'active_companies'    => $active,
                    'trial_companies'     => $trial,
                    'expired_companies'   => $expired,
                    'suspended_companies' => $suspended,
                    'total_companies'     => $companies->count(),
                    'paying_companies'    => $paying,
                    'mrr'                 => $mrr,
                    'arr'                 => $arr,
                    'arpu'                => $arpu,
                    'currency'            => 'PKR',
                    // Gateway-only metrics — no payment gateway, so null (frontend shows "—").
                    'failed_payments'     => null,
                ],
                'mrr_by_plan'       => $mrrByPlan,
                'company_growth'    => $this->monthlyCounts('companies'),
                'user_growth'       => $this->monthlyCounts('users'),
                'generated_at'      => Carbon::now()->toDateTimeString(),
                'note'              => 'Revenue is computed from stored plan prices (no payment gateway).',
            ];
        }));
    }

    /** New rows per month for the last 12 months (for the growth bar/line charts). */
    private function monthlyCounts(string $table): array
    {
        $out = [];
        try {
            $start = Carbon::now()->startOfMonth()->subMonths(11);
            $rows  = DB::table($table)
                ->where('created_at', '>=', $start)
                ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as ym, COUNT(*) as n")
                ->groupBy('ym')->pluck('n', 'ym');

            for ($i = 0; $i < 12; $i++) {
                $m = $start->copy()->addMonths($i)->format('Y-m');
                $out[] = ['month' => $m, 'count' => (int) ($rows[$m] ?? 0)];
            }
        } catch (\Throwable $e) {
            // table missing / no created_at → empty series
        }
        return $out;
    }

    /** Subscribers table (Mockup 3): one row per shop with plan, dates, state. */
    public function subscriptions(Request $request)
    {
        $plans = config('plans.plans', []);
        $companies = Company::withoutGlobalScopes()->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'plan', 'is_active', 'is_trial', 'trial_ends_at', 'subscription_ends_at', 'last_verified_at', 'created_at']);

        $rows = $companies->map(function (Company $c) use ($plans) {
            $info = Subscription::info($c);
            return [
                'id'            => $c->id,
                'name'          => $c->name,
                'email'         => $c->email,
                'plan'          => $c->plan ?: 'basic',
                'price_monthly' => (int) ($plans[$c->plan]['price_monthly'] ?? 0),
                'currency'      => $plans[$c->plan]['currency'] ?? 'PKR',
                'started'       => $c->created_at,
                'renewal_on'    => $c->subscription_ends_at,
                'last_online'   => $c->last_verified_at,
                'state'         => $info['state'],      // active | trial | grace | expired | none
                'days_left'     => $info['days_left'],
                'is_active'     => (bool) $c->is_active,
            ];
        });

        return response()->json(['subscribers' => $rows]);
    }
}
