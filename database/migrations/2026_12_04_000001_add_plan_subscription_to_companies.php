<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subscription plans + trial/renewal dates for each shop.
 * hasColumn-guarded so the desktop OTA migrator can re-apply it safely.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'plan')) {
                $table->string('plan', 32)->default('basic')->after('name');
            }
            if (!Schema::hasColumn('companies', 'is_trial')) {
                $table->boolean('is_trial')->default(0)->after('plan');
            }
            if (!Schema::hasColumn('companies', 'trial_ends_at')) {
                $table->date('trial_ends_at')->nullable()->after('is_trial');
            }
            if (!Schema::hasColumn('companies', 'subscription_ends_at')) {
                $table->date('subscription_ends_at')->nullable()->after('trial_ends_at');
            }
            if (!Schema::hasColumn('companies', 'backup_mode')) {
                $table->string('backup_mode', 32)->nullable()->after('subscription_ends_at');
            }
            if (!Schema::hasColumn('companies', 'onedrive_folder')) {
                $table->string('onedrive_folder', 512)->nullable()->after('backup_mode');
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            foreach (['plan', 'is_trial', 'trial_ends_at', 'subscription_ends_at', 'backup_mode', 'onedrive_folder'] as $col) {
                if (Schema::hasColumn('companies', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
