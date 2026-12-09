<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * last_verified_at (SaaS command center, Phase 3): the last time this shop successfully reached
 * the cloud (refreshed on login + the desktop status poll). Used for "last online" in the panel
 * and as future tamper-safety for offline expiry. hasColumn-guarded for desktop OTA re-apply.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'last_verified_at')) {
                $table->timestamp('last_verified_at')->nullable()->after('seat_limit');
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (Schema::hasColumn('companies', 'last_verified_at')) {
                $table->dropColumn('last_verified_at');
            }
        });
    }
};
