<?php

namespace App\Http\Middleware;

use Closure;

/**
 * Lock a desktop install's cloud-sync token to the sync endpoints only.
 *
 * Every desktop .exe carries a Passport personal-access token (named "desktop-<companyId>",
 * minted by site:installer / site:full-installer) in its plain-text www/.env. Anyone at that PC
 * can read it, so without this a copied token is a full API login as the site's admin
 * (products, users, reports, settings...). Here a "desktop-*" token may ONLY call what the
 * desktop actually uses (SyncPush / SyncPull / DesktopLicense / CodeUpdate); anything else = 403.
 *
 * Safe for sync: SyncPush treats a whole-batch non-2xx as infrastructure and keeps the rows
 * pending (softRetry), so a missing path here can delay a push but never drop data.
 *
 * Only bearer-token requests are inspected: the browser SPA authenticates with the
 * laravel_token cookie (TransientToken, no name) and normal logins use "Access Token".
 */
class RestrictDesktopToken
{
    /** Exact api paths (no "api/" prefix) a desktop sync token may call. */
    public const ALLOWED = [
        'ping',
        'pos/offline_sync',
        'offline/sync_ops',
        'sync/pull',
        'license/activate',
        'license/check',
        'code/manifest',
    ];

    public function handle($request, Closure $next)
    {
        // The desktop never receives desktop tokens; and with the DB down the guard can't resolve.
        if (config('sync.role') === 'desktop' || $request->bearerToken() === null || !\App\Support\DbHealth::isUp()) {
            return $next($request);
        }

        $user  = $request->user('api');
        $token = $user ? $user->token() : null;
        $name  = $token && isset($token->name) ? (string) $token->name : '';

        if (str_starts_with($name, 'desktop-')) {
            // A super-admin is not limited to one company, so its token would pull (and push into)
            // EVERY site's data. A desktop install must always sync as a user of its own site.
            if ($user->is_super_admin) {
                return response()->json(['message' => 'A desktop install cannot sync as the platform super-admin. Rebuild this site\'s installer.'], 403);
            }
            $path = preg_replace('#^api/#', '', ltrim($request->path(), '/'));
            if (!in_array($path, self::ALLOWED, true)) {
                return response()->json(['message' => 'This sync token may only be used for desktop sync.'], 403);
            }
        }

        return $next($request);
    }
}
