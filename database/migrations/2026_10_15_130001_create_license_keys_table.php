<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-site + per-DEVICE license keys (activation + central block).
 *
 * A site (company) has many keys; each key activates on exactly ONE computer — it binds to that
 * machine's fingerprint the first time it's used and can't be moved to a second machine. The
 * super-admin generates keys per site, sees every key + which device/when, and can BLOCK a key so
 * that shop's POS stops working on its next online check (within the offline grace window).
 *
 * `status`:
 *   - 'unused'  = generated, not yet activated on any machine
 *   - 'active'  = activated + bound to device_fingerprint
 *   - 'blocked' = super-admin revoked it (device locks on next check / when grace expires)
 *
 * Lives on the cloud (authority) AND on desktop installs (shipped via DesktopMigrator on OTA) so a
 * shop can keep a local copy if ever needed; the cloud row is always authoritative.
 *
 * Also adds `companies.require_activation` (default OFF) so licensing can be switched ON per site —
 * existing installs keep working untouched until the super-admin turns it on and hands out keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('license_keys')) {
            Schema::create('license_keys', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id')->index();
                $table->string('key', 32)->unique();                 // e.g. ABCD-EFGH-JKLM-NPQR
                $table->string('status', 10)->default('unused');     // unused | active | blocked
                $table->string('device_fingerprint', 64)->nullable()->index(); // SHA-256 hex, set on activation
                $table->string('device_label', 190)->nullable();     // hostname shown to super-admin
                $table->timestamp('activated_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();        // bumped on each device check-in
                $table->timestamp('blocked_at')->nullable();
                $table->unsignedInteger('created_by')->nullable();    // super-admin user id
                $table->string('notes', 255)->nullable();
                $table->timestamps();
                $table->index(['company_id', 'status']);
            });
        }

        if (Schema::hasTable('companies') && !Schema::hasColumn('companies', 'require_activation')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->boolean('require_activation')->default(0)->after('offline_enabled');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('companies') && Schema::hasColumn('companies', 'require_activation')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->dropColumn('require_activation');
            });
        }
        Schema::dropIfExists('license_keys');
    }
};
