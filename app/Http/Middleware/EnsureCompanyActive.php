<?php

namespace App\Http\Middleware;

use App\Models\Company;
use Closure;
use Illuminate\Support\Facades\Auth;

/**
 * Phase 2 — locks out users whose company has been suspended
 * (companies.is_active = 0) by the super-admin.
 *
 * The super-admin (company_id = NULL) is never locked out.
 * Mirrors the app's existing Is_Active middleware pattern.
 */
class EnsureCompanyActive
{
    public function handle($request, Closure $next)
    {
        // DB down -> skip fast (resolving the user + company would hang on a stopped MySQL).
        if (!\App\Support\DbHealth::isUp()) {
            return $next($request);
        }

        $user = $request->user() ?: Auth::user();

        if ($user && !$user->is_super_admin && !empty($user->company_id)) {
            $company = Company::find($user->company_id);
            if (!$company || !$company->is_active) {
                // API/SPA request -> 403 JSON; classic web request -> logout + redirect.
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'Your company account has been suspended.'], 403);
                }
                Auth::logout();
                return redirect('/login')->with('erro_login', 'Your company account has been suspended. Please contact support.');
            }

            // "Last online": on the CLOUD, an authenticated request IS cloud contact. Throttled to
            // once/hour so it's a cheap write. Skipped on desktop (local DB ≠ cloud contact).
            if (config('sync.role') !== 'desktop'
                && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'last_verified_at')
                && (!$company->last_verified_at || $company->last_verified_at->lt(now()->subHour()))) {
                \Illuminate\Support\Facades\DB::table('companies')->where('id', $company->id)
                    ->update(['last_verified_at' => now()]);
            }

            // Subscription expiry (Phase 3). Shadow-safe: wouldLock() logs in shadow mode and returns
            // whether the shop is expired; we only actually block when enforcement is ON (shouldLock).
            if (\App\Support\Subscription::wouldLock($company) && \App\Support\Subscription::shouldLock($company)) {
                $mode = config('subscription.lock_mode', 'block');
                $isWrite = in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
                if ($mode !== 'read_only' || $isWrite) {
                    $msg = 'Your subscription has expired. Please renew to continue.';
                    if ($request->expectsJson()) {
                        return response()->json(['message' => $msg, 'subscription' => 'expired'], 423);
                    }
                    Auth::logout();
                    return redirect('/login')->with('erro_login', $msg);
                }
            }
        }

        return $next($request);
    }
}
