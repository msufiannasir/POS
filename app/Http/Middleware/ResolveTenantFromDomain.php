<?php

namespace App\Http\Middleware;

use App\Models\CompanyDomain;
use Closure;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;

/**
 * Phase 5 — resolves the current company from the request Host header, so a
 * client can reach the app on their own domain (abx.com) or their subdomain
 * (abx.eliteposapp.com) and see only their data — even before logging in.
 *
 * Runs EARLY (before session/auth). Behaviour:
 *   - Host matches a VERIFIED company_domains row  -> bind that company as the
 *     current tenant + force generated URLs to that host.
 *   - Host does not match (e.g. the main app domain, localhost, the super-admin
 *     panel) -> do nothing; the user-based ResolveTenant middleware still applies.
 *
 * This "fall through on no match" is deliberate (additive & safe for a shared
 * install). For a pure per-domain SaaS you would instead abort(404) on no match
 * — see MULTI_TENANCY_PLAN.md §9.5.
 */
class ResolveTenantFromDomain
{
    public function handle($request, Closure $next)
    {
        // DB down -> skip fast; the domain lookup would hang ~10-20s on a stopped MySQL.
        if (!\App\Support\DbHealth::isUp()) {
            return $next($request);
        }

        // Safe-by-default: if the table doesn't exist yet (code deployed before the
        // cutover migration ran, a fresh test DB, etc.) simply skip — never 500.
        if (!$this->domainsTableExists()) {
            return $next($request);
        }

        $host = strtolower($request->getHost()); // no port

        // Fail SAFE on a DB hiccup here, same as the isUp()/hasTable() guards above. The quick
        // isUp() probe can pass yet the real connection be refused a moment later (a desktop
        // startup/restart gap where the bundled MariaDB is briefly not listening). Previously that
        // threw straight out of ->first() and 500'd the desktop start page. Domain-based tenancy is
        // additive (no match = fall through), so on any DB error we simply skip resolution and
        // continue — the offline-shell middleware upstream still catches a truly-down DB.
        try {
            $companyDomain = CompanyDomain::whereNotNull('verified_at')
                ->where('domain', $host)
                ->first();
        } catch (\Throwable $e) {
            return $next($request);
        }

        if ($companyDomain && $companyDomain->company) {
            app()->instance('currentCompany', $companyDomain->company);
            app()->instance('currentCompanyDomain', $companyDomain);

            // make url()/asset()/route() generate links back to THIS host
            URL::forceRootUrl($request->getSchemeAndHttpHost());
        }

        return $next($request);
    }

    /** Cached per request-process so we don't hit information_schema every request. */
    private function domainsTableExists(): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = Schema::hasTable('company_domains');
            } catch (\Throwable $e) {
                $exists = false;
            }
        }
        return $exists;
    }
}
