<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backup health ledger (super-admin SaaS command center, Phase 2).
 * One row per backup attempt so the panel can show "Backup health" (Completed / In progress /
 * Failed + last-run time + size) per shop. Written by BackupEngine::run() wherever it runs
 * (cloud now; desktop reports up via sync later). hasTable-guarded for desktop OTA re-apply.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_backups')) {
            return;
        }
        Schema::create('company_backups', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->string('kind', 16)->default('local');       // local | cloud
            $table->string('status', 16)->default('running');    // running | completed | failed
            $table->unsignedBigInteger('size_mb')->nullable();
            $table->string('filename', 255)->nullable();
            $table->string('path', 512)->nullable();             // absolute path (super-admin download)
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_backups');
    }
};
