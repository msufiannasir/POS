<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-product DEFAULT DISCOUNT — auto-applied as the line discount when the product is added to a
 * sale (Quick Sale / Full POS). `default_discount` = the value; `default_discount_type` = 'percent'
 * (a % off) or 'amount' (a fixed PKR off per unit).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'default_discount')) {
                $table->decimal('default_discount', 12, 2)->nullable()->default(0)->after('wholesale_qty');
            }
            if (!Schema::hasColumn('products', 'default_discount_type')) {
                $table->string('default_discount_type', 10)->nullable()->default('percent')->after('default_discount');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'default_discount_type')) $table->dropColumn('default_discount_type');
            if (Schema::hasColumn('products', 'default_discount')) $table->dropColumn('default_discount');
        });
    }
};
