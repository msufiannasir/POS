<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class Role extends Model
{
    protected $guarded = ['id'];
    protected $fillable = array('name','status', 'label', 'description');

    /**
     * Per-company roles.
     *
     * Roles are scoped to the current company so one tenant cannot see or edit
     * another tenant's roles — BUT the NULL-company "template" roles (the shared
     * Owner / Simple customer used by the platform super-admin and cloned during
     * onboarding) are ALWAYS visible. Without that exception, role RESOLUTION
     * (`$user->roles()->first()`, `Role::findOrFail(...)`, policy `$permission->roles`)
     * breaks whenever a super-admin is "viewing a company" — their own NULL-company
     * role would be scoped out, 500-ing the dashboard. Other companies' roles
     * (company_id = someone else) are still filtered out, so isolation holds.
     */
    protected static function booted()
    {
        static::addGlobalScope('company', function (Builder $builder) {
            // A company sees its OWN roles plus the shared NULL-company templates.
            $scopeTo = function ($cid) use ($builder) {
                $builder->where(function ($q) use ($cid) {
                    $q->where('roles.company_id', $cid)->orWhereNull('roles.company_id');
                });
            };

            if (app()->bound('currentCompany')) {
                $scopeTo(app('currentCompany')->id);
                return;
            }

            // Fail-closed fallback: if a non-super-admin is authenticated but no company
            // was bound, scope to THEIR company (+ templates) so another tenant's roles
            // never leak. hasUser() avoids recursion (User carries a company scope too).
            $user = self::resolvedTenantUserForScope();
            if ($user && !empty($user->company_id)) {
                $scopeTo($user->company_id);
            } elseif ($user) {
                // Authed tenant with no company -> only the shared templates.
                $builder->whereNull('roles.company_id');
            }
            // else: super-admin / CLI / guest -> unscoped (unchanged).
        });

        // Auto-stamp new roles with the current company (kept isolated).
        static::creating(function ($model) {
            if (!empty($model->company_id)) {
                return;
            }
            if (app()->bound('currentCompany')) {
                $model->company_id = app('currentCompany')->id;
                return;
            }
            $user = self::resolvedTenantUserForScope();
            if ($user && !empty($user->company_id)) {
                $model->company_id = $user->company_id;
            }
        });
    }

    /** The company (tenant) this role belongs to (NULL = global template). */
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Current NON super-admin user, only if the guard already resolved it (no lazy
     * resolution -> no recursion through this scope). Null for super-admin/guest/CLI.
     */
    protected static function resolvedTenantUserForScope()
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
                // guard unavailable — try the next.
            }
        }
        return null;
    }

    /** Escape hatch: query roles across ALL companies (super-admin). */
    public function scopeAllCompanies(Builder $query)
    {
        return $query->withoutGlobalScope('company');
    }

    public function permissions()
    {
        return $this->belongsToMany(Permission::class);
    }

    public function givePermissionTo(Permission $permission)
    {
        return $this->permissions()->save($permission);
    }
    /**
     * Determine if the user may perform the given permission.
     *
     * @param  Permission $permission
     * @return boolean
     */
    public function hasPermission(Permission $permission, User $user)
    {
        return $this->hasRole($permission->roles);
    }
    /**
     * Determine if the role has the given permission.
     *
     * @param  mixed $permission
     * @return boolean
     */
    public function inRole($permission)
    {
        if (is_string($permission)) {
            return $this->permissions->contains('name', $permission);
        }
        return !!$permission->intersect($this->permissions)->count();
    }
}
