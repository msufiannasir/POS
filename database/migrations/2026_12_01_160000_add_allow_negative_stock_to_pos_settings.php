<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Allow Negative Stock / Sales" per-shop toggle. OFF by default so existing behaviour
 * (block overselling) is preserved; when ON, sales are allowed past available stock and
 * product_warehouse.qte may go negative.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_settings') && !Schema::hasColumn('pos_settings', 'allow_negative_stock')) {
            Schema::table('pos_settings', function (Blueprint $table) {
                $table->boolean('allow_negative_stock')->default(0)->after('products_per_page');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pos_settings', 'allow_negative_stock')) {
            Schema::table('pos_settings', function (Blueprint $table) {
                $table->dropColumn('allow_negative_stock');
            });
        }
    }
};
