<?php

namespace App\Http\Middleware;

use Closure;

/**
 * Phase 2 — restricts a route to the platform super-admin only
 * (users.is_super_admin = 1, company_id = NULL). Company staff — even a
 * company's own "admin" — are rejected. Works under both the web and api
 * (Passport) guards via $request->user().
 */
class EnsureSuperAdmin
{
    public function handle($request, Closure $next)
    {
        $user = $request->user();
        if (!$user || !$user->is_super_admin) {
            abort(403, 'Super-admin access only.');
        }

        return $next($request);
    }
}
