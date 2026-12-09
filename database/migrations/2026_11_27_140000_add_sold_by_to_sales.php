<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * sales.sold_by_label — who/where the sale came from (e.g. "📱 Hamza" for a phone "Sell here"
 * sale the cashier completed on the till). Null for ordinary till sales. Shown on the sale
 * detail + the Sales list so the owner can see which salesman made which sale.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('sales', 'sold_by_label')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->string('sold_by_label', 190)->nullable()->after('user_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sales', 'sold_by_label')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn('sold_by_label');
            });
        }
    }
};
