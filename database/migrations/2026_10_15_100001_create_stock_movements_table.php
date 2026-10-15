<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two-way stock sync — the CLOUD→LOCAL half.
 *
 * `stock_movements` is an append-only ledger on the CLOUD. A deliberate, cloud-origin
 * stock change (the "Set stock to N" action, or an adjustment created directly on the
 * cloud) records a signed `delta` here. SyncController@pull serves recent rows; a desktop
 * applies each one as `qte = max(0, qte + delta)` so a central stock correction reaches
 * the shop WITHOUT overwriting the shop's own offline sales (which only move qte via
 * their own per-shop paths and are never recorded here).
 *
 * `stock_movements_applied` lives on the DESKTOP and records which movement_uuids have
 * already been applied, so a pull is idempotent (a movement is applied exactly once).
 *
 * Both tables are created on every install (cloud + desktop); each side uses the one it
 * needs. Resolution is by product `code` (the cross-system natural key), never by id.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('stock_movements')) {
            Schema::create('stock_movements', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('movement_uuid', 64)->unique();      // per-row global id (idempotency)
                $table->unsignedInteger('company_id')->index();
                $table->string('product_code', 192)->index();       // natural key — resolve product on the shop
                $table->integer('warehouse_id');
                $table->integer('product_variant_id')->nullable();
                $table->double('delta');                            // signed: +in / -out
                $table->string('reason', 40)->nullable();           // 'set_stock' | 'adjustment' (audit)
                $table->timestamp('created_at')->nullable()->index(); // 30-day pull window
            });
        }

        if (!Schema::hasTable('stock_movements_applied')) {
            Schema::create('stock_movements_applied', function (Blueprint $table) {
                $table->string('movement_uuid', 64)->primary();
                $table->timestamp('applied_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements_applied');
        Schema::dropIfExists('stock_movements');
    }
};
