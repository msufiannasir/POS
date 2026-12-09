<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Carry the kept-bill attachment id through the phone bill-scan handoff, so the till can link the
 * original scanned bill to the sale it becomes (record-keeping for phone-scanned bills).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mobile_bill_pushes') && !Schema::hasColumn('mobile_bill_pushes', 'bill_scan_id')) {
            Schema::table('mobile_bill_pushes', function (Blueprint $table) {
                $table->unsignedBigInteger('bill_scan_id')->nullable()->after('items');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mobile_bill_pushes', 'bill_scan_id')) {
            Schema::table('mobile_bill_pushes', function (Blueprint $table) {
                $table->dropColumn('bill_scan_id');
            });
        }
    }
};
