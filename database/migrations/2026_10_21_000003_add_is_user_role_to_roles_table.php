<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddIsUserRoleToRolesTable extends Migration
{
    /**
     * Marks a role as a per-USER custom access set (created when an admin edits a
     * single user's access). These are hidden from the normal role pickers.
     */
    public function up()
    {
        if (Schema::hasTable('roles') && !Schema::hasColumn('roles', 'is_user_role')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->boolean('is_user_role')->default(0)->after('name');
            });
        }
    }

    public function down()
    {
        if (Schema::hasTable('roles') && Schema::hasColumn('roles', 'is_user_role')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->dropColumn('is_user_role');
            });
        }
    }
}
