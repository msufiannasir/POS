<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddScopeToCompanyFeaturesTable extends Migration
{
    /**
     * Who turned a feature OFF: 'superadmin' (provider/plan — the shop owner can't
     * re-enable it) or 'owner' (the shop chose to hide it, and can turn it back on).
     * disabledFeatures() = union of both, so gating is unchanged. Existing rows were
     * all set by the super admin, so they default to 'superadmin'.
     */
    public function up()
    {
        if (Schema::hasTable('company_features') && !Schema::hasColumn('company_features', 'scope')) {
            Schema::table('company_features', function (Blueprint $table) {
                $table->string('scope', 20)->default('superadmin')->after('feature');
            });
        }
    }

    public function down()
    {
        if (Schema::hasTable('company_features') && Schema::hasColumn('company_features', 'scope')) {
            Schema::table('company_features', function (Blueprint $table) {
                $table->dropColumn('scope');
            });
        }
    }
}
