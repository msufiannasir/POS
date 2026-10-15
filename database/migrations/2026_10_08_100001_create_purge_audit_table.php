<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit trail for permanent site purges. One row is written (inside the purge transaction)
 * for every hard-delete of a company, recording who did it, what was destroyed (per-table
 * row counts), and where the mandatory pre-purge backup was written — so an irreversible
 * action is always accountable and recoverable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('purge_audit')) {
            return;
        }
        Schema::create('purge_audit', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('company_name');
            $t->unsignedBigInteger('actor_user_id')->nullable();
            $t->string('actor_name')->nullable();
            $t->unsignedInteger('total_rows')->default(0);
            $t->json('row_counts');          // {table: rows_deleted}
            $t->string('backup_path')->nullable();
            $t->timestamp('purged_at');
            $t->index('company_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purge_audit');
    }
};
