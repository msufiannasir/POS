<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-company "Enable Offline Mode" toggle (super-admin controlled).
 * Default 1 (ON) so existing behaviour is unchanged; the super-admin can turn it OFF
 * per company from the Sites page. Additive + guarded.
 */
class AddOfflineEnabledToCompaniesTable extends Migration
{
    public function up()
    {
        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'offline_enabled')) {
                $table->boolean('offline_enabled')->default(1)->after('is_active');
            }
        });
    }

    public function down()
    {
        Schema::table('companies', function (Blueprint $table) {
            if (Schema::hasColumn('companies', 'offline_enabled')) {
                $table->dropColumn('offline_enabled');
            }
        });
    }
}
