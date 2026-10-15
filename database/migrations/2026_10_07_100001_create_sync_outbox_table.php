<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Desktop → cloud outbox.
 *
 * On a DESKTOP install (config sync.role = 'desktop') every locally-made
 * transaction is also recorded here as a canonical op. The `sync:push` command
 * drains pending rows up to the cloud whenever internet is available, using the
 * SAME replay endpoints the browser-offline mode uses (pos/offline_sync and
 * offline/sync_ops), so the cloud dedups on client_uuid and never double-applies.
 *
 * On a CLOUD server this table simply stays empty (nothing captures to it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_outbox', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('company_id')->nullable()->index();
            $table->string('entity', 40);                       // sale, sale_return, client, ...
            $table->string('op', 12)->default('create');        // create|update|delete
            $table->string('client_uuid', 64)->unique();        // stable idempotency key
            $table->longText('payload');                        // JSON body to replay on the cloud
            $table->unsignedBigInteger('local_id')->nullable(); // id of the local row that produced this
            $table->string('local_ref', 64)->nullable();        // local invoice Ref (for display)
            $table->string('status', 12)->default('pending');   // pending|error|synced|failed
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->unsignedBigInteger('remote_id')->nullable();// id the cloud assigned on replay
            $table->string('remote_ref', 64)->nullable();       // Ref the cloud assigned
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);                    // drain order: oldest pending first
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_outbox');
    }
};
