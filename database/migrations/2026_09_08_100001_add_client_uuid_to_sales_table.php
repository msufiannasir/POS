<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline mode — Phase 1.1 (idempotency key).
 *
 * Adds `sales.client_uuid`: a UUID minted on the device for each offline sale.
 * The same offline sale may be uploaded more than once (e.g. the server saved
 * it but the acknowledgement was lost), so we make (company_id, client_uuid)
 * UNIQUE — the second upload is rejected/short-circuited instead of creating a
 * duplicate. Online sales leave client_uuid NULL; MySQL treats NULLs as
 * distinct in a unique index, so unlimited online sales are unaffected.
 *
 * Additive + guarded so it is safe to re-run on any DB (test-pos / elite_pos).
 */
class AddClientUuidToSalesTable extends Migration
{
    public function up()
    {
        Schema::table('sales', function (Blueprint $table) {
            if (!Schema::hasColumn('sales', 'client_uuid')) {
                $table->char('client_uuid', 36)->nullable()->after('Ref');
                $table->unique(['company_id', 'client_uuid'], 'sales_company_client_uuid_unique');
            }
        });
    }

    public function down()
    {
        Schema::table('sales', function (Blueprint $table) {
            if (Schema::hasColumn('sales', 'client_uuid')) {
                $table->dropUnique('sales_company_client_uuid_unique');
                $table->dropColumn('client_uuid');
            }
        });
    }
}
