<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Company;
use App\Support\Plans;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;

/**
 * Tenant-facing subscription view. A shop sees its CURRENT plan and the other available plans, and
 * can request a change. A request is recorded in the activity log (so the super-admin always sees
 * it) and emailed (best-effort) to the Techsols team; the UI also offers a mailto fallback so the
 * message reaches us even when server mail isn't configured. Nothing here changes the plan itself —
 * only the super-admin applies a plan change; this is a request/notification flow.
 */
class SubscriptionController extends Controller
{
    /** Where plan-change requests are sent. */
    private const CONTACT_EMAIL = 'techsolsint@gmail.com';

    /** Current plan + all available plans for the shop's "My Plan" page. */
    public function plans(Request $request)
    {
        $company = Auth::user() && Auth::user()->company_id ? Company::find(Auth::user()->company_id) : null;
        $current = $company && $company->plan ? strtolower((string) $company->plan) : 'basic';

        $plans = [];
        foreach (Plans::all() as $key => $p) {
            $plans[] = [
                'key'               => $key,
                'name'              => $p['name'] ?? ucfirst($key),
                'tagline'           => $p['tagline'] ?? '',
                'price_monthly'     => (int) ($p['price_monthly'] ?? 0),
                'price_monthly_usd' => (int) ($p['price_monthly_usd'] ?? 0),
                'currency'          => $p['currency'] ?? 'PKR',
                'storage_gb'        => $p['storage_gb'] ?? null,
                'seat_limit'        => $p['seat_limit'] ?? null,
                'included'          => array_values((array) ($p['included'] ?? [])),
                'excluded'          => array_values((array) ($p['excluded'] ?? [])),
                'is_current'        => $key === $current,
            ];
        }

        return response()->json([
            'current'       => $current,
            'plans'         => $plans,
            'contact_email' => self::CONTACT_EMAIL,
            'company'       => $company ? $company->name : null,
            'ends_at'       => $company && isset($company->subscription_ends_at) ? (string) $company->subscription_ends_at : null,
        ]);
    }

    /** Record + notify a plan-change request from the shop. Never changes the plan directly. */
    public function requestChange(Request $request)
    {
        $data = $request->validate([
            'plan'    => 'required|string|in:' . implode(',', Plans::keys() ?: ['basic']),
            'message' => 'nullable|string|max:1000',
        ]);

        $user    = Auth::user();
        $company = $user && $user->company_id ? Company::find($user->company_id) : null;
        $shop    = $company ? $company->name : 'Unknown shop';
        $current = $company && $company->plan ? (string) $company->plan : 'basic';
        $target  = Plans::get($data['plan'])['name'] ?? $data['plan'];
        $who     = trim(($user->firstname ?? '') . ' ' . ($user->lastname ?? '')) ?: ($user->username ?? ($user->email ?? 'a user'));

        // Record in the activity log so the super-admin sees the request regardless of mail setup.
        try {
            ActivityLog::record(
                'subscription.change_request',
                "{$shop}: {$who} requested the {$target} plan (currently " . ucfirst($current) . ')'
                    . (!empty($data['message']) ? " — \"{$data['message']}\"" : ''),
                'company', $company->id ?? null, true
            );
        } catch (\Throwable $e) { /* non-fatal */ }

        // Best-effort email to the Techsols team (never fail the request if mail isn't configured).
        $emailed = false;
        try {
            $body = "Plan change request\n\n"
                . "Shop: {$shop}\n"
                . "Requested by: {$who} (" . ($user->email ?? '—') . ")\n"
                . 'Current plan: ' . ucfirst($current) . "\n"
                . "Requested plan: {$target}\n"
                . (!empty($data['message']) ? "Message: {$data['message']}\n" : '');
            Mail::raw($body, function ($m) use ($shop) {
                $m->to(self::CONTACT_EMAIL)->subject('Plan change request — ' . $shop);
            });
            $emailed = true;
        } catch (\Throwable $e) { /* mail not set up — activity log + mailto fallback cover it */ }

        return response()->json([
            'success'       => true,
            'emailed'       => $emailed,
            'contact_email' => self::CONTACT_EMAIL,
            'message'       => "Your request for the {$target} plan has been sent to Techsols. We'll contact you shortly.",
        ]);
    }
}
