<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A phone can run SEVERAL bills at once ("＋ New bill" for the next customer). Each scan carries a
 * per-phone bill number so the till routes it to the right bill tab — (device_id, bill_seq) → one
 * tab. Nullable (defaults to bill 1) + hasColumn-guarded; no behaviour change for a single bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('scan_events') && !Schema::hasColumn('scan_events', 'bill_seq')) {
            Schema::table('scan_events', function (Blueprint $table) {
                $table->unsignedInteger('bill_seq')->nullable()->default(1)->after('device_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('scan_events') && Schema::hasColumn('scan_events', 'bill_seq')) {
            Schema::table('scan_events', function (Blueprint $table) {
                $table->dropColumn('bill_seq');
            });
        }
    }
};
