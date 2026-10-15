<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline stock management — idempotency key for offline PURCHASES.
 *
 * Mirrors sales.client_uuid: a device-minted UUID so a purchase uploaded twice
 * (lost acknowledgement) is saved once. UNIQUE (company_id, client_uuid); online
 * purchases stay NULL (MySQL treats NULLs as distinct). Additive + guarded.
 */
class AddClientUuidToPurchasesTable extends Migration
{
    public function up()
    {
        Schema::table('purchases', function (Blueprint $table) {
            if (!Schema::hasColumn('purchases', 'client_uuid')) {
                $table->char('client_uuid', 36)->nullable()->after('Ref');
                $table->unique(['company_id', 'client_uuid'], 'purchases_company_client_uuid_unique');
            }
        });
    }

    public function down()
    {
        Schema::table('purchases', function (Blueprint $table) {
            if (Schema::hasColumn('purchases', 'client_uuid')) {
                $table->dropUnique('purchases_company_client_uuid_unique');
                $table->dropColumn('client_uuid');
            }
        });
    }
}
