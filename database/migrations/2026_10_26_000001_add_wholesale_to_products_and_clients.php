<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wholesale feature.
 *  - products / product_variants get a nullable `wholesale_price` (the "thok" rate). NULL/0
 *    means "no wholesale rate set" → the POS falls back to the normal retail `price`.
 *  - clients get a `customer_type` ('retail' | 'wholesale', default 'retail'). A wholesale
 *    customer selected in the POS auto-applies wholesale prices.
 * Guarded with hasColumn so it is safe to re-run (desktop DesktopMigrator applies it over OTA).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'wholesale_price')) {
                $table->double('wholesale_price', 10, 0)->nullable()->after('price');
            }
        });

        Schema::table('product_variants', function (Blueprint $table) {
            if (!Schema::hasColumn('product_variants', 'wholesale_price')) {
                $table->double('wholesale_price', 10, 0)->nullable()->after('price');
            }
        });

        Schema::table('clients', function (Blueprint $table) {
            if (!Schema::hasColumn('clients', 'customer_type')) {
                $table->string('customer_type')->default('retail')->after('name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'wholesale_price')) {
                $table->dropColumn('wholesale_price');
            }
        });

        Schema::table('product_variants', function (Blueprint $table) {
            if (Schema::hasColumn('product_variants', 'wholesale_price')) {
                $table->dropColumn('wholesale_price');
            }
        });

        Schema::table('clients', function (Blueprint $table) {
            if (Schema::hasColumn('clients', 'customer_type')) {
                $table->dropColumn('customer_type');
            }
        });
    }
};
