<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * products.salt — the drug's active ingredient / generic formula (e.g. "Paracetamol" for Panadol).
 * Pharmacy staff search by salt to find every brand that contains it. Nullable; blank for non-pharma
 * shops. Searchable via smartSearch (name + code + barcode + salt).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('products', 'salt')) {
            Schema::table('products', function (Blueprint $table) {
                $table->string('salt', 255)->nullable()->after('name')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'salt')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('salt');
            });
        }
    }
};
