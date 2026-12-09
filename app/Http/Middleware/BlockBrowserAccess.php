<?php

namespace App\Http\Middleware;

use App\Support\DesktopLicense;
use Closure;
use Illuminate\Http\Request;

/**
 * DESKTOP-ONLY LOCK (desktop installs only).
 *
 * A desktop install serves its UI from a small local web server on 127.0.0.1:8899. That is
 * bound to the machine only (never the network), but a person at that same PC could still open
 * a normal browser at http://127.0.0.1:8899 and use the POS outside its app window. This blocks
 * that: the embedded PHPDesktop window is given a marked User-Agent (settings.json ->
 * command_line_switches.user-agent, containing DESKTOP_UI_KEY); any request WITHOUT that marker
 * is treated as a stray browser and refused. Result: the POS only runs inside its own window.
 *
 * SAFETY — this can never lock a user out of their own app:
 *   - Completely inert on the cloud (isDesktop() is false) and when DESKTOP_UI_LOCK is off.
 *   - Fail-OPEN: if the key is unset, or ANYTHING throws, the request is allowed through. The
 *     lock only ever ADDS a block when it is certain the marker is configured and missing.
 *
 * Not bypass-proof (the customer owns the PC; the marker lives on disk) — like the licensing
 * model, the goal is to stop CASUAL browser use, not to be unbreakable DRM.
 */
class BlockBrowserAccess
{
    public function handle(Request $request, Closure $next)
    {
        try {
            // CARVE-OUT (plan Phase 3.2): the mobile companion is REACHED FROM OTHER DEVICES (a
            // phone on the same Wi-Fi), which of course don't carry the desktop window's UA marker.
            // So the scanner page (/m) and its API (/api/mobile/*, /api/scan/*) must pass the UA lock.
            // Everything else stays locked to the app window. These routes are still guarded by
            // MobileLanGuard (LAN IPs only) + ConfineMobileToken + the one-time pairing token.
            if ($request->is('m') || $request->is('api/mobile/*') || $request->is('api/scan/*')) {
                return $next($request);
            }
            // Same carve-out for the customer price-check page (/cp) + its public read-only API.
            if ($request->is('cp') || $request->is('api/shop/*')) {
                return $next($request);
            }
            // Public signed invoice-download link (sent to the customer on WhatsApp) — opened on the
            // customer's own phone, so it can't carry the desktop window's UA marker. Authorised by
            // its signed URL; generated on the fly (nothing stored).
            if ($request->is('invoice/*')) {
                return $next($request);
            }

            if (DesktopLicense::isDesktop()
                && filter_var(env('DESKTOP_UI_LOCK', false), FILTER_VALIDATE_BOOLEAN)) {
                $key = trim((string) env('DESKTOP_UI_KEY', ''));
                if ($key !== '' && !str_contains((string) $request->header('User-Agent', ''), $key)) {
                    return $this->blocked($request);
                }
            }
        } catch (\Throwable $e) {
            // Fail-open: a lock bug must never take the POS down.
        }

        return $next($request);
    }

    /** A plain 403 — JSON for API/XHR, a short HTML notice for a page load. */
    private function blocked(Request $request)
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => 'Please open the Techsols POS desktop app. The POS does not run in a web browser.',
            ], 403);
        }

        $html = <<<'HTML'
<!doctype html><html><head><meta charset="utf-8"><title>Techsols POS</title>
<style>html,body{height:100%;margin:0}body{display:flex;align-items:center;justify-content:center;
font-family:Segoe UI,Arial,sans-serif;background:#0f172a;color:#e2e8f0}
.box{max-width:460px;text-align:center;padding:32px}
h1{font-size:20px;margin:0 0 12px}p{color:#94a3b8;line-height:1.5;margin:0}</style></head>
<body><div class="box"><h1>Open the Techsols POS app</h1>
<p>This point-of-sale runs only in its desktop application window, not in a web browser.
Please launch Techsols POS from your desktop icon.</p></div></body></html>
HTML;

        return response($html, 403)->header('Content-Type', 'text/html');
    }
}
