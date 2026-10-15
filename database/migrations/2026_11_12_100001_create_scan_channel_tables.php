<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Live scan channel (mobile companion — plan Phase 3).
 *
 *  scan_sessions : a heartbeat from the till (Quick Sale) saying "I'm open for company X" (+ which
 *                  bill is active, for the phone's display). The phone reads this to show whether a
 *                  till is listening. One row per (company_id, user_id), upserted on a timer.
 *  scan_events   : a queue. The phone PUSHES a scanned code here; the till PULLS pending rows and
 *                  injects each into whatever bill is currently open, then marks them consumed.
 *
 * On the desktop these tables live in the local DB (LAN mode); on the cloud they relay across
 * networks (cloud fallback). The code is identical — only the server location differs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scan_sessions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('company_id')->index();
            $table->unsignedInteger('user_id');
            $table->string('bill_label', 60)->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'user_id']);
        });

        Schema::create('scan_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('company_id');
            $table->string('code', 190);
            $table->unsignedInteger('qty')->default(1);
            $table->string('status', 16)->default('pending');   // pending | consumed
            $table->unsignedBigInteger('device_id')->nullable(); // which phone sent it (mobile_devices.id)
            $table->timestamps();

            $table->index(['company_id', 'status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scan_events');
        Schema::dropIfExists('scan_sessions');
    }
};
