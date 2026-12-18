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
            if ($offline = $this->offlineShell()) {
                return $offline;
            }
        }

        try {
            return $next($request);
        } catch (\Throwable $e) {
            // The quick pre-check (a cached ~3s TCP probe) can say "up" while the real connection
            // is refused mid-request — a startup/restart gap where the bundled MariaDB is briefly
            // not listening (e.g. a second launch killed and restarted mysqld, or the window loaded
            // a hair before the DB was ready). Without this, that gap hard-500s the desktop window
            // ("No connection could be made …") with no recovery. Instead, for an HTML navigation,
            // kick the DB, drop the stale "up" verdict, and serve the offline shell so the POS boots
            // offline and reconnects on its own next load.
            if ($this->isHtmlNavigation($request) && $this->isDbConnectionError($e)) {
                \App\Support\DesktopDb::ensureStarted();
                DbHealth::forget();
                if ($offline = $this->offlineShell()) {
                    return $offline;
                }
            }
            throw $e;
        }
    }

    /** The static offline shell response, or null if the file is missing. */
    private function offlineShell()
    {
        $shell = public_path('offline.html');
        if (is_file($shell)) {
            return response(file_get_contents($shell), 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                // Never let a browser/proxy cache this DB-down fallback as the real shell.
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]);
        }
        return null;
    }

    /** True if the throwable (or anything in its chain) is a DB connection failure. */
    private function isDbConnectionError(\Throwable $e): bool
    {
        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            if ($cur instanceof \PDOException || $cur instanceof \Illuminate\Database\QueryException) {
                // SQLSTATE connection classes + the common Windows/Linux "can't reach the server"
                // driver codes/messages. 2002/2003 = can't connect, 2006 = gone away, 08S01/08006.
                if (preg_match(
                    '/SQLSTATE\[(HY000|08S01|08006|08001)\]|\b(2002|2003|2006|2013)\b|actively refused|Connection refused|No connection could be made|server has gone away|Lost connection/i',
                    (string) $cur->getMessage()
                )) {
                    return true;
                }
            }
        }
        return false;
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
