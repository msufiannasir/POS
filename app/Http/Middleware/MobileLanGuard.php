<?php

namespace App\Http\Middleware;

use Closure;

/**
 * LAN-only guard for the mobile companion on a DESKTOP install (plan Phase 3.2 hardening).
 *
 * The desktop web server is opened to the local network (0.0.0.0:8899) so a phone on the same
 * Wi-Fi can reach the scanner. As defence-in-depth behind the Windows firewall (Private profile),
 * this restricts the mobile/scan endpoints to loopback (the till itself) + private/LAN client IPs,
 * so nothing routable from outside the shop network can reach them even if the firewall is mis-set.
 *
 * Inert on the CLOUD (sync.role !== 'desktop'): there the phone legitimately connects over the
 * internet from an arbitrary public IP, so no subnet restriction applies. Fail-open on an unknown
 * client IP so a quirk can never lock the till out of its own scan channel.
 */
class MobileLanGuard
{
    public function handle($request, Closure $next)
    {
        if (config('sync.role') !== 'desktop') {
            return $next($request);
        }

        if ($this->isLocal((string) $request->ip())) {
            return $next($request);
        }

        return response()->json([
            'message' => "The scanner is only reachable on the shop's local network.",
        ], 403);
    }

    private function isLocal(string $ip): bool
    {
        if ($ip === '') return true;                                   // unknown → fail open
        if ($ip === '127.0.0.1' || $ip === '::1') return true;         // the till (loopback)
        if (strpos($ip, '10.') === 0) return true;                     // RFC1918
        if (strpos($ip, '192.168.') === 0) return true;                // RFC1918
        if (strpos($ip, '169.254.') === 0) return true;                // IPv4 link-local
        if (preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $ip)) return true; // 172.16–31
        if (strpos($ip, 'fc') === 0 || strpos($ip, 'fd') === 0) return true;  // IPv6 ULA
        if (strpos($ip, 'fe80') === 0) return true;                    // IPv6 link-local
        return false;
    }
}
