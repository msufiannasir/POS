<?php

namespace App\Support;

/**
 * Builds the URL a phone opens to pair (plan Phase 3.2).
 *
 * On a DESKTOP install the phone must reach the shop's laptop over the local network, so the URL
 * uses the laptop's LAN IP (http://<lan-ip>:8899/m…) — reachable fully offline, no internet. On the
 * CLOUD it uses the exact origin the shop owner is browsing (https://<their-host>/m…).
 */
class LanAddress
{
    /** The desktop's primary LAN IPv4, or null if it can't be determined / is only loopback. */
    public static function lanIp(): ?string
    {
        $host = @gethostname();
        if (!$host) return null;
        $ip = @gethostbyname($host);
        if (!$ip || $ip === $host) return null;
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return null;
        if (strpos($ip, '127.') === 0) return null;
        return $ip;
    }

    /** Full scanner URL for a pairing token, LAN on desktop, same-origin on cloud. */
    public static function mobileUrl(string $token): string
    {
        if (DesktopLicense::isDesktop()) {
            $ip = self::lanIp() ?: '127.0.0.1';   // fallback is loopback (only the laptop itself)
            $base = 'http://' . $ip . ':8899';
        } else {
            $base = rtrim(request()->getSchemeAndHttpHost(), '/');
        }
        return $base . '/m#p=' . $token;
    }

    /** Full customer price-check URL for a shop QR token (LAN on desktop, same-origin on cloud). */
    public static function priceCheckUrl(string $token): string
    {
        if (DesktopLicense::isDesktop()) {
            $ip = self::lanIp() ?: '127.0.0.1';
            $base = 'http://' . $ip . ':8899';
        } else {
            $base = rtrim(request()->getSchemeAndHttpHost(), '/');
        }
        return $base . '/cp#t=' . $token;
    }
}
