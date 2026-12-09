<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Let the shop name a phone WHEN generating its pairing QR ("Ali's phone"), so the paired device —
 * and every bill/sale that phone creates on the till — is tagged with that name (who did the sale).
 * The name is entered on the web, stored on the pairing token, and applied as the device_label at
 * pair time. Nullable + hasColumn-guarded (DesktopMigrator-safe); no behaviour change when unset.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pairing_tokens') && !Schema::hasColumn('pairing_tokens', 'device_label')) {
            Schema::table('pairing_tokens', function (Blueprint $table) {
                $table->string('device_label', 120)->nullable()->after('lan_hint');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pairing_tokens') && Schema::hasColumn('pairing_tokens', 'device_label')) {
            Schema::table('pairing_tokens', function (Blueprint $table) {
                $table->dropColumn('device_label');
            });
        }
    }
};
