<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Carriage Fee" on quotations — an extra delivery/carriage charge added to the Grand Total,
 * alongside Shipping. Additive, nullable default 0 (existing quotations are unaffected).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('quotations', 'carriage_fee')) {
            Schema::table('quotations', function (Blueprint $table) {
                $table->decimal('carriage_fee', 10, 2)->nullable()->default(0)->after('shipping');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('quotations', 'carriage_fee')) {
            Schema::table('quotations', function (Blueprint $table) {
                $table->dropColumn('carriage_fee');
            });
        }
    }
};
