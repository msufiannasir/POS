<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

/**
 * Make ROLES per-company (multi-tenant isolation).
 *
 * Before: `roles` had no company_id and was GLOBALLY SHARED — every company's
 * users pointed at the same role rows (e.g. role id 1 "Owner"), so a tenant admin
 * with the `roles` permission could edit/delete role definitions used by ALL
 * companies. `permissions` stays a global catalog; only ROLES become per-company.
 *
 * This migration:
 *   1) adds a nullable `company_id` to `roles`,
 *   2) for every (company, shared-role) pair actually used by a tenant's users,
 *      CLONES the role (with its permission_role rows) as a company-owned copy and
 *      repoints that company's users (`users.role_id` + `role_user`) to the clone.
 *
 * The original rows (company_id = NULL) are KEPT as global templates: used by the
 * platform super-admin (company_id NULL) and as the source onboarding clones from.
 *
 * Idempotent: re-running finds no tenant user still pointing at a NULL-company
 * role, so it does nothing. Transactional.
 */
class RolesPerCompany extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('roles', 'company_id')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->unsignedInteger('company_id')->nullable()->after('id')->index();
            });
        }

        DB::transaction(function () {
            // (company_id, role_id) pairs where a REAL tenant user (company_id not
            // null) still uses a role that is a GLOBAL template (roles.company_id null).
            $pairs = DB::table('users as u')
                ->join('roles as r', 'r.id', '=', 'u.role_id')
                ->whereNotNull('u.company_id')
                ->whereNull('r.company_id')
                ->whereNull('u.deleted_at')
                ->select('u.company_id', 'u.role_id')
                ->distinct()
                ->get();

            foreach ($pairs as $pair) {
                $cid    = $pair->company_id;
                $origId = $pair->role_id;
                $orig   = DB::table('roles')->where('id', $origId)->first();
                if (!$orig) {
                    continue;
                }

                // 1) clone the role as a company-owned copy
                $cloneId = DB::table('roles')->insertGetId([
                    'company_id'  => $cid,
                    'name'        => $orig->name,
                    'label'       => $orig->label ?? $orig->name,
                    'description' => $orig->description ?? null,
                    'status'      => $orig->status ?? 0,
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);

                // 2) copy its permissions (permission_role rows)
                $permIds = DB::table('permission_role')->where('role_id', $origId)->pluck('permission_id');
                $rows = [];
                foreach ($permIds as $pid) {
                    $rows[] = ['permission_id' => $pid, 'role_id' => $cloneId];
                }
                if (!empty($rows)) {
                    DB::table('permission_role')->insert($rows);
                }

                // 3) repoint this company's users to the clone
                DB::table('users')
                    ->where('company_id', $cid)
                    ->where('role_id', $origId)
                    ->update(['role_id' => $cloneId]);

                // 4) repoint the role_user pivot for this company's users
                DB::statement(
                    'UPDATE role_user ru
                       JOIN users u ON u.id = ru.user_id
                        SET ru.role_id = ?
                      WHERE u.company_id = ? AND ru.role_id = ?',
                    [$cloneId, $cid, $origId]
                );
            }
        });
    }

    public function down()
    {
        // Best-effort reverse: repoint tenant users back to the matching global
        // template (by name) and delete the per-company clones. Full point-in-time
        // recovery should come from a DB backup taken before this migration.
        if (Schema::hasColumn('roles', 'company_id')) {
            DB::transaction(function () {
                $clones = DB::table('roles')->whereNotNull('company_id')->get();
                foreach ($clones as $clone) {
                    $template = DB::table('roles')
                        ->whereNull('company_id')
                        ->where('name', $clone->name)
                        ->first();
                    if ($template) {
                        DB::table('users')->where('role_id', $clone->id)->update(['role_id' => $template->id]);
                        DB::statement('UPDATE role_user SET role_id = ? WHERE role_id = ?', [$template->id, $clone->id]);
                    }
                    DB::table('permission_role')->where('role_id', $clone->id)->delete();
                    DB::table('roles')->where('id', $clone->id)->delete();
                }
            });

            Schema::table('roles', function (Blueprint $table) {
                $table->dropColumn('company_id');
            });
        }
    }
}
