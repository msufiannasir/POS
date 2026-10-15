<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pay-by-QR: let each shop UPLOAD its own QR image per method instead of relying on a
 * system-generated QR built from the typed number. Stores the saved image filename
 * (served from public/images) per method; nullable so shops that only typed a number
 * still work (the POS falls back to the generated QR when no image is uploaded).
 * Guarded with hasColumn so DesktopMigrator can re-apply it over OTA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('pos_settings', 'payqr_easypaisa_img')) {
                $table->string('payqr_easypaisa_img')->nullable()->after('payqr_default_method');
            }
            if (!Schema::hasColumn('pos_settings', 'payqr_jazzcash_img')) {
                $table->string('payqr_jazzcash_img')->nullable()->after('payqr_easypaisa_img');
            }
            if (!Schema::hasColumn('pos_settings', 'payqr_bank_img')) {
                $table->string('payqr_bank_img')->nullable()->after('payqr_jazzcash_img');
            }
            if (!Schema::hasColumn('pos_settings', 'payqr_raast_img')) {
                $table->string('payqr_raast_img')->nullable()->after('payqr_bank_img');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pos_settings', function (Blueprint $table) {
            foreach ([
                'payqr_easypaisa_img', 'payqr_jazzcash_img',
                'payqr_bank_img', 'payqr_raast_img',
            ] as $col) {
                if (Schema::hasColumn('pos_settings', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
