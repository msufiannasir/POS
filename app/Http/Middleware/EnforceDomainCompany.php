<?php

namespace App\Http\Middleware;

use App\Models\CompanyDomain;
use Closure;
use Illuminate\Support\Facades\Schema;

/**
 * Domain-authoritative tenant check (API).
 *
 * When a request arrives on a VERIFIED custom domain, the logged-in user must
 * belong to the company that owns that domain — otherwise 403. This makes the
 * domain authoritative for API access, on top of the user-based row scoping.
 *
 * Fail-open cases (intentional, so normal usage keeps working):
 *   - the host is not a registered/verified custom domain (e.g. the main app
 *     URL, localhost) -> no domain owner to enforce, fall through to user scope;
 *   - no authenticated user yet -> the auth guard handles it;
 *   - super-admin (platform operator) -> allowed on any domain.
 */
class EnforceDomainCompany
{
    public function handle($request, Closure $next)
    {
        // If the DB is unreachable, skip the domain lookup entirely — otherwise the connect
        // hangs ~10-20s on a stopped MySQL (filtered port) and slows every request. Fail-open
        // is safe here: with no DB there is nothing to serve anyway.
        if (!\App\Support\DbHealth::isUp()) {
            return $next($request);
        }

        if (!$this->domainsTableExists()) {
            return $next($request); // safe pre-migration
        }

        $host = strtolower($request->getHost()); // hostname only, no port
        $companyDomain = CompanyDomain::whereNotNull('verified_at')->where('domain', $host)->first();

        // Not a verified custom domain -> nothing domain-specific to enforce.
        if (!$companyDomain) {
            return $next($request);
        }

        $user = $request->user() ?: auth()->user();
        if (!$user) {
            return $next($request); // let the auth middleware deal with anonymous access
        }

        // Platform super-admin may operate on any company's domain.
        if (!empty($user->is_super_admin)) {
            return $next($request);
        }

        // Strict: the user's company must own this domain.
        if ((int) $user->company_id !== (int) $companyDomain->company_id) {
            return response()->json([
                'message' => 'This account does not belong to this domain.',
            ], 403);
        }

        return $next($request);
    }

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
