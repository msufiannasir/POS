<?php

namespace App\Http\Middleware;

use App\Support\DesktopDb;
use App\Support\DesktopHardening;
use App\Support\DesktopLauncher;
use App\Support\DesktopLicense;
use App\Support\DesktopMigrator;
use Closure;
use Illuminate\Http\Request;

/**
 * DB WATCHDOG (desktop installs only).
 *
 * Runs on every API request and makes sure the bundled MariaDB is up, restarting it within a few
 * seconds if it ever drops. This keeps the local database continuously available for sales / edits
 * / deletes / sync — so a momentarily-down DB (restart, PC sleep, a stray shutdown) can never break
 * the app the way it did before.
 *
 * It also runs any PENDING migrations after an OTA code update (DesktopMigrator) so a code update
 * that adds tables/columns takes effect with no reinstall — both are cheap, debounced no-ops once
 * settled.
 *
 * Cheap: DesktopDb::ensureStarted() is debounced (~8s) + checks health first, so almost every call
 * is a no-op early-return — it does NOT ping the DB on every request. DesktopMigrator is a marker
 * compare that no-ops once the code version has been migrated. Wrapped in try/catch so the watchdog
 * can never itself break a request. Completely inert on the cloud (SYNC_ROLE != desktop) and on
 * non-Windows hosts.
 */
class EnsureDesktopDb
{
    /**
     * API paths that must keep working even when the install is NOT licensed — so the SPA can boot,
     * learn its license state, show the Activation / Locked screen, and recover (activate / be
     * unblocked). Everything else is hard-gated with a 423 when the device isn't licensed.
     */
    private function allowedWhenUnlicensed(Request $request): bool
    {
        return $request->is(
            'api/ping',
            'api/license/*',
            'api/sync/*',        // status (reports the lock) + pull/push (so an unblock lands)
            'api/get_user_auth', // shell bootstrap
            'api/user'
        );
    }

    public function handle(Request $request, Closure $next)
    {
        try {
            DesktopDb::ensureStarted();
            // After an OTA code update, apply any new migrations (idempotent; desktop-only; no-op
            // once the running code version has been migrated).
            DesktopMigrator::ensureMigrated();
            // One-time: remove server secrets older installers shipped + give this install its own
            // Passport keys (also creates them on a fresh install, before the auth guard needs them).
            DesktopHardening::ensureHardened();
            // Keep the launcher in step with the code (it lives outside www, so OTA can't swap it).
            DesktopLauncher::ensureCurrent();
            // Automatic daily backup (Max/Pro desktop shops). Desktop-only, once/day, spawned
            // detached so it never blocks this request. No-op on the cloud and for Basic shops.
            \App\Support\BackupEngine::runOncePerDay();

            // LICENSE GATE (desktop-only, fail-open until the cloud asserts licensing): once this
            // install is blocked or needs activation, hard-stop the POS by rejecting its API calls
            // with 423 — except the handful the shell needs to show the gate screen + recover.
            if (DesktopLicense::isDesktop() && !$this->allowedWhenUnlicensed($request)) {
                $gate = DesktopLicense::gate();
                if (!($gate['ok'] ?? true)) {
                    return response()->json([
                        'message'        => $gate['reason'] ?? 'This POS is not licensed on this computer.',
                        'license_status' => $gate['status'] ?? 'needs_activation',
                    ], 423);
                }
            }
        } catch (\Throwable $e) {
            // The watchdog is best-effort; never let it interfere with the actual request.
        }

        return $next($request);
    }
}
