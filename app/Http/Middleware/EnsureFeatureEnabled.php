<?php

namespace App\Http\Middleware;

use Closure;

/**
 * Per-company feature access — the BACKEND enforcement (the real boundary).
 *
 * Maps the incoming /api path to a feature (config/features.php) and blocks the
 * request (403) if that feature is DISABLED for the current company.
 *
 *   - Super-admin -> always allowed (full access to manage everything).
 *   - No tenant bound (guest / CLI) -> nothing to gate.
 *   - Path not mapped to any feature -> allowed.
 */
class EnsureFeatureEnabled
{
    public function handle($request, Closure $next)
    {
        // DB down -> nothing to gate, and resolving the user would hit the DB. Skip fast.
        if (!\App\Support\DbHealth::isUp()) {
            return $next($request);
        }

        $user = $request->user();

        // Super-admin bypass — they keep full access.
        if ($user && $user->is_super_admin) {
            return $next($request);
        }

        // No company resolved for the request -> nothing to gate.
        if (!app()->bound('currentCompany')) {
            return $next($request);
        }

        $feature = $this->featureForPath($request);
        if ($feature && !app('currentCompany')->featureEnabled($feature)) {
            abort(403, 'This feature is not enabled for your company.');
        }

        return $next($request);
    }

    /** Resolve which feature (if any) an /api path belongs to. */
    private function featureForPath($request): ?string
    {
        $path = preg_replace('#^api/#', '', ltrim($request->path(), '/')); // "products/5"

        foreach (config('features', []) as $key => $def) {
            foreach (($def['paths'] ?? []) as $prefix) {
                if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                    return $key;
                }
            }
        }
        return null;
    }
}
