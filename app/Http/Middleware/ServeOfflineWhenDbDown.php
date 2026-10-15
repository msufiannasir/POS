<?php

namespace App\Http\Middleware;

use App\Support\DbHealth;
use Closure;

/**
 * Serve the static offline shell when the database is unreachable.
 *
 * The SPA shell route ("/") needs the DB (auth:web loads the user, settings, modules), so a
 * cold page load with MySQL down would 500. The service worker normally serves offline.html
 * instead — but only AFTER an online visit has installed it. This middleware makes the SERVER
 * itself return the offline shell when the DB is down, so the POS boots offline even on a
 * first/cold load, with no dependency on the service worker being pre-installed.
 *
 * Only intercepts GET HTML navigations; API/asset/POST requests fall through untouched.
 * Placed at the FRONT of the web group so it runs before auth:web ever touches the DB.
 */
class ServeOfflineWhenDbDown
{
    public function handle($request, Closure $next)
    {
        if ($this->isHtmlNavigation($request) && !DbHealth::isUp()) {
            // Desktop build reached with its DB down (e.g. ElitePOS.exe launched directly, or
            // the URL opened in a normal browser instead of via launch.bat). Kick the bundled
            // MariaDB so the app self-heals within seconds; serve the offline shell meanwhile.
            \App\Support\DesktopDb::ensureStarted();
            $shell = public_path('offline.html');
            if (is_file($shell)) {
                return response(file_get_contents($shell), 200, [
                    'Content-Type' => 'text/html; charset=UTF-8',
                    // Never let a browser/proxy cache this DB-down fallback as the real shell.
                    'Cache-Control' => 'no-store, no-cache, must-revalidate',
                ]);
            }
        }

        return $next($request);
    }

    private function isHtmlNavigation($request): bool
    {
        if (!$request->isMethod('GET')) {
            return false;
        }
        if ($request->is('api/*')) {
            return false;
        }
        // A real page navigation asks for HTML; XHR/asset requests do not.
        return $request->acceptsHtml() && strpos((string) $request->header('Accept'), 'text/html') !== false;
    }
}
