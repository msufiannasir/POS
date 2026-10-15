<?php

namespace App\Http\Middleware;

use App\Models\Company;
use Closure;

/**
 * Resolves the "current company" (tenant) for the request from the logged-in
 * user, and binds it into the container as `currentCompany`.
 *
 * The BelongsToCompany trait reads that binding to scope every query.
 *
 * Rules:
 *   - A normal user has users.company_id set -> that company becomes current.
 *   - The platform super-admin (company_id = NULL) can OPTIONALLY filter their
 *     view to one company by selecting it — stored in the `elite_view_company`
 *     cookie (NOT a login/impersonation: Auth::user() is always the super-admin).
 *       * cookie set + valid -> bind that company -> data views filter to it.
 *       * no cookie          -> bind nothing      -> super-admin sees all companies.
 *     The super-admin management pages use non-scoped models, so they stay global.
 *   - Guests / CLI / a not-yet-migrated DB -> nothing is bound.
 *
 * SECURITY: the cookie is only honoured for is_super_admin users. A non-super-admin
 * cookie is ignored, and a super-admin can access every company anyway, so this is
 * a view filter, not a security boundary.
 */
class ResolveTenant
{
    public function handle($request, Closure $next)
    {
        // DB down -> nothing to resolve, and resolving the user would hit the DB. Skip fast.
        if (!\App\Support\DbHealth::isUp()) {
            return $next($request);
        }

        $user = $request->user() ?: auth()->user();

        if ($user && $user->is_super_admin) {
            // Super-admin: optional "view as company" filter via the cookie.
            $selected = $request->cookie('elite_view_company');
            if (!empty($selected)) {
                $company = Company::find($selected);
                if ($company) {
                    app()->instance('currentCompany', $company);
                }
            }
            // no cookie -> nothing bound -> sees all companies
        } elseif ($user && !empty($user->company_id)) {
            // Normal user -> their own company (unchanged).
            $company = Company::find($user->company_id);
            if ($company) {
                app()->instance('currentCompany', $company);
            }
        }

        return $next($request);
    }
}
