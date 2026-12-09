<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Storage quota + seat limit per shop (super-admin SaaS command center, Phase 1).
 *  - storage_limit_mb      : per-shop override of the plan's storage_gb (null = inherit plan).
 *  - storage_used_mb       : last computed usage snapshot (DB + uploaded files), written by StorageMeter.
 *  - storage_calculated_at : when that snapshot was taken (panel reads the snapshot, never live-du).
 *  - seat_limit            : per-shop override of the plan's seat_limit (null = inherit plan).
 * All nullable + hasColumn-guarded so the desktop DesktopMigrator can re-apply it safely over OTA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'storage_limit_mb')) {
                $table->unsignedBigInteger('storage_limit_mb')->nullable()->after('onedrive_folder');
            }
            if (!Schema::hasColumn('companies', 'storage_used_mb')) {
                $table->unsignedBigInteger('storage_used_mb')->nullable()->after('storage_limit_mb');
            }
            if (!Schema::hasColumn('companies', 'storage_calculated_at')) {
                $table->timestamp('storage_calculated_at')->nullable()->after('storage_used_mb');
            }
            if (!Schema::hasColumn('companies', 'seat_limit')) {
                $table->unsignedInteger('seat_limit')->nullable()->after('storage_calculated_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            foreach (['storage_limit_mb', 'storage_used_mb', 'storage_calculated_at', 'seat_limit'] as $col) {
                if (Schema::hasColumn('companies', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
