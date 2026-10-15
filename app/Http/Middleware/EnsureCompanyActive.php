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
        }

        return $next($request);
    }
}
