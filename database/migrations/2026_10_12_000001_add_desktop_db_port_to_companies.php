<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each company that gets a single-file desktop installer is assigned a UNIQUE local DB port
 * (so several single-site apps run on one PC without colliding on a shared port). The port is
 * allocated from a pool on site creation, stored here, baked into that site's installer, and
 * FREED (set null) when the site is deleted so a future site can reuse it. See PortAllocator.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'desktop_db_port')) {
                $table->unsignedInteger('desktop_db_port')->nullable()->after('id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (Schema::hasColumn('companies', 'desktop_db_port')) {
                $table->dropColumn('desktop_db_port');
            }
        });
    }
};
