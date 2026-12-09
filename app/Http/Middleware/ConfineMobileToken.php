<?php

namespace App\Http\Middleware;

use Closure;

/**
 * Lock a paired PHONE's token to the mobile companion endpoints only (plan Phase 4 hardening).
 *
 * Pairing (MobilePairController@pair) issues the phone a Passport token named "Mobile Scanner…".
 * That token authenticates as the shop's owner/service user, so without this it would be a full
 * API login (products, users, reports, settings…). Here a "Mobile Scanner*" token may ONLY call
 * what the phone actually uses — pairing confirm, product lookup, checkout, and the live scan
 * channel — anything else = 403. Pairing itself (mobile/pair) is public and tokenless, so it's
 * unaffected. Mirrors RestrictDesktopToken (the same lock for desktop sync tokens).
 *
 * Only bearer-token requests are inspected: the browser SPA / till use the laravel_token cookie
 * (TransientToken, no name) and normal logins use "Access Token", so neither is ever confined.
 */
class ConfineMobileToken
{
    /** Exact api paths (no "api/" prefix) a phone token may call. */
    public const ALLOWED = [
        'mobile/me',
        'mobile/resolve',
        'mobile/checkout',
        'mobile/product/refdata',
        'mobile/product/lookup',
        'mobile/product/create',
        'mobile/proof',
        'mobile/bill-scan',     // Scan Bill: phone → AI extract
        'mobile/bill-push',     // Scan Bill: phone → store items for a target
        'mobile/sale-status',   // + a trailing /{id} (stripped below)
        'scan/push',
        'scan/status',
        'ai_assistant/command', // AI Voice Assistant (read-only) from the phone companion
    ];

    public function handle($request, Closure $next)
    {
        if ($request->bearerToken() === null || !\App\Support\DbHealth::isUp()) {
            return $next($request);
        }

        $user  = $request->user('api');
        $token = $user ? $user->token() : null;
        $name  = $token && isset($token->name) ? (string) $token->name : '';

        if (str_starts_with($name, 'Mobile Scanner')) {
            $path = preg_replace('#^api/#', '', ltrim($request->path(), '/'));
            $base = preg_replace('#/\d+$#', '', $path);   // strip a trailing /{id} (e.g. sale-status/5)
            if (!in_array($path, self::ALLOWED, true) && !in_array($base, self::ALLOWED, true)) {
                return response()->json(['message' => 'This phone is limited to the scanner app.'], 403);
            }
        }

        return $next($request);
    }
}
