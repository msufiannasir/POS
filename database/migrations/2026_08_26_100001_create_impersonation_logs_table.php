<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit trail for user impersonation.
 *
 * One row per start/stop event. The `impersonator_id` is always the ORIGINAL
 * super-admin, taken server-side (from the authenticated request / session) —
 * never from a browser-supplied value.
 */
class CreateImpersonationLogsTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('impersonation_logs')) {
            return;
        }

        Schema::create('impersonation_logs', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->bigIncrements('id');
            $table->unsignedInteger('impersonator_id')->index();          // the super-admin (server-side)
            $table->unsignedInteger('impersonated_user_id')->nullable()->index();
            $table->unsignedInteger('company_id')->nullable()->index();
            $table->string('action', 10);                                 // 'start' | 'stop'
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down()
    {
        Schema::dropIfExists('impersonation_logs');
    }
}
