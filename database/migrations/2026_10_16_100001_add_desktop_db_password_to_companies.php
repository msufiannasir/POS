<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-site password for the DESKTOP install's bundled MariaDB, set from the super-admin panel.
 *
 * Stored on the cloud ENCRYPTED (Company cast 'encrypted', cloud APP_KEY). Each change bumps
 * `desktop_db_password_version`; the shop receives {version, password} in sync/pull, applies it
 * (App\Support\DesktopDbAuth) and reports the version it applied on its next pull, which fills
 * the `_applied_*` columns so the panel can show whether the shop has picked it up.
 *
 * Empty/NULL password = no password (the original behaviour; the DB runs with --skip-grant-tables).
 * Columns also land on desktop installs via DesktopMigrator, where they stay unused.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('companies') || Schema::hasColumn('companies', 'desktop_db_password')) {
            return;
        }
        Schema::table('companies', function (Blueprint $table) {
            $table->text('desktop_db_password')->nullable();
            $table->unsignedInteger('desktop_db_password_version')->default(0);
            $table->unsignedInteger('desktop_db_password_applied_version')->nullable();
            $table->timestamp('desktop_db_password_applied_at')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('companies') && Schema::hasColumn('companies', 'desktop_db_password')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->dropColumn([
                    'desktop_db_password', 'desktop_db_password_version',
                    'desktop_db_password_applied_version', 'desktop_db_password_applied_at',
                ]);
            });
        }
    }
};
