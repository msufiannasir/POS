<?php

namespace App\Support;

/**
 * SSL CA bundle for all cloud HTTPS calls made by a DESKTOP install.
 *
 * The bundled desktop PHP ships with no curl.cainfo / openssl.cafile, so every HTTPS request to the
 * cloud failed with "unable to get local issuer certificate" — which made cloudReachable() throw
 * (permanent false "Offline") AND broke sync push/pull, so cloud plan/feature changes never reached
 * the shop. We bundle Mozilla's cacert.pem at the app root and point Guzzle's `verify` option at it.
 *
 * Returns the bundled bundle path when present (desktop), or `true` to use the system trust store
 * (cloud server / local dev, which already have CA roots). NEVER returns false — SSL stays verified.
 */
class CloudCa
{
    public static function verify(): string|bool
    {
        $ca = base_path('cacert.pem');
        return is_file($ca) ? $ca : true;
    }
}
