<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateActivityLogsTable extends Migration
{
    /**
     * Audit trail of key actions (who did what, when). Powers the
     * "employee activity" daily alert + the Audit Log screen.
     */
    public function up()
    {
        if (Schema::hasTable('activity_logs')) {
            return;
        }

        Schema::create('activity_logs', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id')->nullable();
            $table->string('action');                 // e.g. sale.delete, discount.large, customer.delete
            $table->string('entity')->nullable();     // e.g. sale, client
            $table->integer('entity_id')->nullable();
            $table->string('description', 500)->nullable();
            $table->boolean('sensitive')->default(0); // flag for the "unusual activity" alert
            $table->text('meta')->nullable();         // json extras
            $table->string('ip', 64)->nullable();
            $table->unsignedInteger('company_id')->nullable()->index();
            $table->timestamps();
            $table->index(['company_id', 'created_at']);
            $table->index(['company_id', 'user_id']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('activity_logs');
    }
}
