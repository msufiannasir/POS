<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mobile activity monitor: one row per action a paired phone performs — add a product, make a
 * standalone sale, or send/remove an item to the till. The shop owner (when the super-admin grants
 * the `mobile_monitor` feature) sees this in Settings → Mobile Activity. device_label is snapshotted
 * so history survives if the device row is later deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_activity_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('company_id')->index();
            $table->unsignedBigInteger('device_id')->nullable()->index();
            $table->string('device_label', 120)->nullable();
            $table->string('type', 20);                 // product_add | sale | scan_add | scan_remove
            $table->string('title', 190);               // product name / "Sale"
            $table->string('detail', 190)->nullable();  // code / invoice ref
            $table->decimal('amount', 15, 2)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_activity_logs');
    }
};
