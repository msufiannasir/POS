<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Custom product attributes (shop-defined spec fields, e.g. Warranty / Material / Voltage):
 *  - products.attributes : per-product values as a JSON object { "Warranty": "2 years", ... }
 *  - product_attribute_defs : the per-company list of attribute NAMES (so the grid + add-product
 *    show consistent columns/fields; values are filled per product).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('products', 'attributes')) {
            Schema::table('products', function (Blueprint $table) {
                $table->text('attributes')->nullable()->after('note');
            });
        }

        if (!Schema::hasTable('product_attribute_defs')) {
            Schema::create('product_attribute_defs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id')->nullable()->index();
                $table->string('name', 100);
                $table->integer('position')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_attribute_defs');
        if (Schema::hasColumn('products', 'attributes')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('attributes');
            });
        }
    }
};
