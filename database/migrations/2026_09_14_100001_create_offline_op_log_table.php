<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Central idempotency log + temp->real id map for the generic offline framework.
 *
 * Every offline transaction (sale return, quotation, expense, ...) carries a device-minted
 * client_uuid. When it is replayed via OfflineSyncController@sync_ops, a row is written here
 * so the SAME op can never be applied twice (retry-safe), and target_id records the real DB
 * id of the created row — which Phase 2 will use to remap references to offline-created
 * master data.
 */
class CreateOfflineOpLogTable extends Migration
{
    public function up()
    {
        Schema::create('offline_op_log', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('company_id')->nullable()->index();
            $table->string('client_uuid', 64);
            $table->string('entity', 40);            // e.g. 'sale_return', 'quotation'
            $table->string('op', 12)->default('create');
            $table->unsignedBigInteger('target_id')->nullable(); // real id of the created row
            $table->string('status', 12)->default('applied');    // applied | error
            $table->text('message')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            // client_uuid is globally unique; the composite guards a tenant race.
            $table->unique(['company_id', 'client_uuid'], 'offline_op_company_uuid_unique');
            $table->index('client_uuid', 'offline_op_client_uuid_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('offline_op_log');
    }
}
