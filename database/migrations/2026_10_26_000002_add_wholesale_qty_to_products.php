<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quantity-based wholesale pricing: `wholesale_qty` is the MINIMUM quantity on a sale line that
 * qualifies the product for its `wholesale_price` (the "buy this much → get the thok rate" break).
 * NULL/0 = no quantity break (wholesale then applies only to wholesale-type customers). Mirrors
 * [[wholesale-feature]]. Guarded with hasColumn so DesktopMigrator can re-apply it over OTA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'wholesale_qty')) {
                $table->double('wholesale_qty', 10, 2)->nullable()->after('wholesale_price');
            }
        });

        Schema::table('product_variants', function (Blueprint $table) {
            if (!Schema::hasColumn('product_variants', 'wholesale_qty')) {
                $table->double('wholesale_qty', 10, 2)->nullable()->after('wholesale_price');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'wholesale_qty')) {
                $table->dropColumn('wholesale_qty');
            }
        });

        Schema::table('product_variants', function (Blueprint $table) {
            if (Schema::hasColumn('product_variants', 'wholesale_qty')) {
                $table->dropColumn('wholesale_qty');
            }
        });
    }
};
