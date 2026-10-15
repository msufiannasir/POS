<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quick Sale configurable keyboard shortcuts.
 *
 * Stores ONLY overrides on top of config/shortcuts.php defaults:
 *   - company override : company_id set, user_id NULL
 *   - user override    : company_id set, user_id set
 *
 * Also registers the `quick_sale_shortcuts_company` permission and grants it
 * to every role that can already manage settings (`setting_system`).
 *
 * Idempotent / guarded so it is safe to re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('quick_sale_shortcuts')) {
            Schema::create('quick_sale_shortcuts', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('company_id')->nullable()->index();
                $table->unsignedInteger('user_id')->nullable()->index();
                $table->string('action', 64);
                $table->string('shortcut', 64);
                $table->timestamps();

                // Guards user-scope uniqueness (user_id is non-null there).
                // Company-scope uniqueness (user_id NULL) is enforced in the
                // service via updateOrCreate, because MySQL treats NULLs as
                // distinct in unique indexes.
                $table->unique(['company_id', 'user_id', 'action'], 'qss_scope_action_unique');
            });
        }

        // ---- register the company-management permission (idempotent) ----
        $permId = DB::table('permissions')->where('name', 'quick_sale_shortcuts_company')->value('id');
        if (!$permId) {
            $permId = DB::table('permissions')->insertGetId([
                'name'        => 'quick_sale_shortcuts_company',
                'label'       => 'Manage company Quick Sale shortcuts',
                'description' => 'Allows editing the company-wide Quick Sale keyboard shortcuts.',
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);
        }

        // Grant it to every role that already has `setting_system` (admins/owners).
        $settingPermId = DB::table('permissions')->where('name', 'setting_system')->value('id');
        if ($permId && $settingPermId) {
            $adminRoleIds = DB::table('permission_role')
                ->where('permission_id', $settingPermId)
                ->pluck('role_id')
                ->unique();

            foreach ($adminRoleIds as $roleId) {
                $exists = DB::table('permission_role')
                    ->where('permission_id', $permId)
                    ->where('role_id', $roleId)
                    ->exists();
                if (!$exists) {
                    DB::table('permission_role')->insert([
                        'permission_id' => $permId,
                        'role_id'       => $roleId,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        $permId = DB::table('permissions')->where('name', 'quick_sale_shortcuts_company')->value('id');
        if ($permId) {
            DB::table('permission_role')->where('permission_id', $permId)->delete();
            DB::table('permissions')->where('id', $permId)->delete();
        }

        Schema::dropIfExists('quick_sale_shortcuts');
    }
};
