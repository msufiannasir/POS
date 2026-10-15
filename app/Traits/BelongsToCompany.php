<?php

namespace App\Traits;

use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;

/**
 * Row-level multi-tenancy.
 *
 * Applied to every tenant-owned model. When a "current company" is resolved for
 * the request (see App\Http\Middleware\ResolveTenant), this trait:
 *   - automatically adds `WHERE company_id = <current>` to every query, and
 *   - automatically stamps `company_id` on newly created rows.
 *
 * Fail-CLOSED by design. Resolution order for a query:
 *   1. `currentCompany` bound (normal request, via ResolveTenant) -> scope to it.
 *   2. Not bound BUT a non-super-admin user is already authenticated -> scope to
 *      THAT user's own company_id (or return nothing if they somehow have none).
 *      This is the safety net: even if tenant resolution was skipped (DB-down path,
 *      a route missing the middleware) or the company row was deleted, a logged-in
 *      tenant can NEVER see another company's data.
 *   3. Neither -> unscoped. This is ONLY the platform super-admin (company_id = NULL),
 *      console/CLI, queued jobs, seeders, or a not-yet-migrated DB — never a normal
 *      authenticated tenant user.
 *
 * The authed-user lookup uses `hasUser()` (guard user already resolved) so it never
 * triggers user resolution — critical, since the User model carries this same trait
 * and a resolving query would otherwise recurse through this scope.
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany()
    {
        static::addGlobalScope('company', function (Builder $builder) {
            $column = $builder->getModel()->getTable() . '.company_id';

            if (app()->bound('currentCompany')) {
                $builder->where($column, app('currentCompany')->id);
                return;
            }

            // Fail-closed fallback for an already-authenticated tenant user.
            $user = self::resolvedTenantUser();
            if ($user) {
                if (!empty($user->company_id)) {
                    $builder->where($column, $user->company_id);
                } else {
                    $builder->whereRaw('1 = 0'); // tenant user with no company -> see nothing
                }
            }
            // else: super-admin / CLI / guest / seeder -> unscoped (unchanged).
        });

        static::creating(function ($model) {
            if (!empty($model->company_id)) {
                return;
            }
            if (app()->bound('currentCompany')) {
                $model->company_id = app('currentCompany')->id;
                return;
            }
            // Never let an authed tenant create an unscoped (cross-company) row.
            $user = self::resolvedTenantUser();
            if ($user && !empty($user->company_id)) {
                $model->company_id = $user->company_id;
            }
        });
    }

    /**
     * The current NON super-admin authenticated user, but ONLY if the guard has
     * already resolved it (no lazy resolution -> no query -> no recursion through
     * this scope). Returns null for super-admins, guests, and CLI.
     */
    protected static function resolvedTenantUser()
    {
        foreach (['api', 'web'] as $guard) {
            try {
                $g = auth()->guard($guard);
                if (method_exists($g, 'hasUser') ? $g->hasUser() : false) {
                    $u = $g->user();
                    if ($u && empty($u->is_super_admin)) {
                        return $u;
                    }
                }
            } catch (\Throwable $e) {
                // guard not configured / unavailable — ignore and try the next.
            }
        }
        return null;
    }

    /**
     * The company (tenant) this record belongs to.
     */
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Escape hatch: query across ALL companies (super-admin / cross-tenant reports).
     * Usage: Product::allCompanies()->get();
     */
    public function scopeAllCompanies(Builder $query)
    {
        return $query->withoutGlobalScope('company');
    }
}
