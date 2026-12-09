<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bulk Product Import — audit trail.
 *
 * One row per committed (or previewed) bulk import run: who ran it, the file,
 * the mode/match-key + column mapping used, the result counts, and the path to
 * the formula-injection-safe error-report CSV. Company-scoped via BelongsToCompany
 * (ProductImport model) so each tenant only sees their own import history.
 *
 * Purely additive + hasTable-guarded so the desktop OTA migrator (DesktopMigrator)
 * can safely re-apply it. Nothing on products / product_variants / product_warehouse
 * is touched — the importer reuses those existing tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_imports')) {
            return;
        }

        Schema::create('product_imports', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();

            $table->string('original_filename')->nullable();
            $table->string('mime')->nullable();
            $table->integer('row_count')->default(0);

            $table->enum('mode', ['create', 'update', 'upsert'])->default('upsert');
            $table->enum('match_key', ['code', 'barcode'])->default('code');
            $table->enum('stock_mode', ['add', 'set', 'ignore'])->default('add');

            $table->integer('created_count')->default(0);
            $table->integer('updated_count')->default(0);
            $table->integer('skipped_count')->default(0);
            $table->integer('error_count')->default(0);

            $table->enum('status', ['previewed', 'completed', 'failed'])->default('previewed');
            $table->string('error_report_path')->nullable();
            $table->json('mapping')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_imports');
    }
};
