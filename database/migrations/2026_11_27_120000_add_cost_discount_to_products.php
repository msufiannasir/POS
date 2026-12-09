<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-product COST discount (value + %/PKR). Used to compute a read-only "Final Cost" (cost minus
 * this discount) on the product form + grid. The "Final Price" uses the existing default_discount.
 * Final values are display-only — the product keeps its original cost/price.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'cost_discount')) {
                $table->decimal('cost_discount', 12, 2)->nullable()->default(0)->after('default_discount_type');
            }
            if (!Schema::hasColumn('products', 'cost_discount_type')) {
                $table->string('cost_discount_type', 10)->nullable()->default('percent')->after('cost_discount');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'cost_discount_type')) $table->dropColumn('cost_discount_type');
            if (Schema::hasColumn('products', 'cost_discount')) $table->dropColumn('cost_discount');
        });
    }
};
