<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pay-by-QR (manual confirm) — MVP, no payment provider.
 * Lets each shop save its own payment number(s) so the POS can show a QR + the number
 * at checkout; the customer pays in their own app and the cashier confirms by hand.
 *  - payqr_enabled: master on/off for the "Pay by QR" button.
 *  - payqr_easypaisa / payqr_jazzcash / payqr_bank / payqr_raast: the shop's own numbers
 *    (nullable; shop fills whichever it uses).
 *  - payqr_default_method: which number the QR shows first (easypaisa|jazzcash|bank|raast).
 * All default OFF/empty so existing shops are unaffected until they opt in.
 * Guarded with hasColumn so DesktopMigrator can re-apply it over OTA; syncs to desktops
 * with the rest of pos_settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('pos_settings', 'payqr_enabled')) {
                $table->boolean('payqr_enabled')->default(0)->after('print_font_size');
            }
            if (!Schema::hasColumn('pos_settings', 'payqr_easypaisa')) {
                $table->string('payqr_easypaisa')->nullable()->after('payqr_enabled');
            }
            if (!Schema::hasColumn('pos_settings', 'payqr_jazzcash')) {
                $table->string('payqr_jazzcash')->nullable()->after('payqr_easypaisa');
            }
            if (!Schema::hasColumn('pos_settings', 'payqr_bank')) {
                $table->string('payqr_bank')->nullable()->after('payqr_jazzcash');
            }
            if (!Schema::hasColumn('pos_settings', 'payqr_raast')) {
                $table->string('payqr_raast')->nullable()->after('payqr_bank');
            }
            if (!Schema::hasColumn('pos_settings', 'payqr_default_method')) {
                $table->string('payqr_default_method')->default('easypaisa')->after('payqr_raast');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pos_settings', function (Blueprint $table) {
            foreach ([
                'payqr_enabled', 'payqr_easypaisa', 'payqr_jazzcash',
                'payqr_bank', 'payqr_raast', 'payqr_default_method',
            ] as $col) {
                if (Schema::hasColumn('pos_settings', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
