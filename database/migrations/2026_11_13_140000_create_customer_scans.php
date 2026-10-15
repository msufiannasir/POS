<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer price-check scan log (plan: "record what customers check").
 *
 * The public /cp price-check page is read-only, but the shop can opt to KEEP A RECORD of what
 * customers scan — which products they checked, the price shown, and whether it was found. Grouped
 * by an anonymous per-device session id (no personal data). Powers a Settings monitor.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customer_scans')) return;

        Schema::create('customer_scans', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('session_id', 64)->nullable()->index();   // anonymous per-device basket id
            $table->string('code', 190);
            $table->string('product_name', 190)->nullable();
            $table->decimal('price', 15, 2)->nullable();
            $table->boolean('found')->default(true);
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_scans');
    }
};
