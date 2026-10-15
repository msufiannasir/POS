<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Console\ClientCommand;
use Laravel\Passport\Console\InstallCommand;
use Laravel\Passport\Console\KeysCommand;
use Laravel\Passport\Passport;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Query\Builder as QueryBuilder;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Schema::defaultStringLength(191);

        /*
         * Phase 3 — Tenant scoping for RAW queries.
         *
         * Eloquent models are auto-scoped by the BelongsToCompany global scope,
         * but raw DB::table() queries bypass it. This macro lets a raw query be
         * scoped to the current company with a single ->tenant() call:
         *
         *     DB::table('sales')->tenant()->sum('GrandTotal');
         *
         * It applies `WHERE <table>.company_id = <current>` ONLY when a company
         * is bound for the request. For the super-admin / CLI / a not-yet-migrated
         * DB (nothing bound), it is a no-op — so cross-company admin reports and
         * the existing single-tenant behaviour still work.
         */
        QueryBuilder::macro('tenant', function ($column = 'company_id') {
            // Resolve an alias if the table was declared as "table as t".
            $from = $this->from;
            if (stripos($from, ' as ') !== false) {
                $parts = preg_split('/\s+as\s+/i', $from);
                $ref = trim(end($parts));
            } else {
                $ref = trim($from);
            }

            // 1) Normal request: scope to the bound company.
            if (app()->bound('currentCompany')) {
                $this->where($ref . '.' . $column, app('currentCompany')->id);
                return $this;
            }

            // 2) FAIL-CLOSED fallback (mirrors the BelongsToCompany Eloquent scope): if a
            // non-super-admin user is already resolved on a guard, scope to THAT user's own
            // company so a raw ->tenant() query can never run unscoped for a tenant — even if
            // ResolveTenant was skipped. hasUser() avoids triggering (recursive) user resolution.
            foreach (['api', 'web'] as $guard) {
                try {
                    $g = auth()->guard($guard);
                    if (method_exists($g, 'hasUser') ? $g->hasUser() : false) {
                        $u = $g->user();
                        if ($u && empty($u->is_super_admin)) {
                            if (!empty($u->company_id)) {
                                $this->where($ref . '.' . $column, $u->company_id);
                            } else {
                                $this->whereRaw('1 = 0'); // tenant user with no company → see nothing
                            }
                            return $this;
                        }
                    }
                } catch (\Throwable $e) {
                    // guard unavailable — try the next.
                }
            }

            // 3) super-admin / CLI / guest / not-yet-migrated DB → unscoped (unchanged).
            return $this;
        });
         /*ADD THIS LINES*/
        $this->commands([
            InstallCommand::class,
            ClientCommand::class,
            KeysCommand::class,
        ]);

         // Set the default guard to 'store' for all 'store/*' routes
        $this->app['router']->matched(function (\Illuminate\Routing\Events\RouteMatched $event) {
            if ($event->route->action['middleware'] === 'auth.store') {
                Auth::shouldUse('store');
            }
        });
    }
}
