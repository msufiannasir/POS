<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FBR Digital Invoicing (REAL-TIME) connection settings — Stage 1 (config only).
 *
 * These hold what a live FBR/PRAL integration needs: the shop's Bearer token, sandbox/production
 * mode, seller NTN/STRN, POS registration id, and a default tax rate. Stage 1 only STORES these
 * (managed in POS Settings). The actual submission to FBR (get the real Unique Invoice Number + QR)
 * is Stage 2 — built + sandbox-certified once the shop supplies the token and FBR's official schema.
 * Separate from the display-only `fbr_*` columns (see add_fbr_to_pos_settings).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_settings', function (Blueprint $table) {
            $table->tinyInteger('fbr_di_enabled')->default(0)->after('fbr_show_barcode');
            $table->string('fbr_di_environment', 20)->default('sandbox')->after('fbr_di_enabled'); // sandbox | production
            $table->text('fbr_di_token')->nullable()->after('fbr_di_environment');                 // PRAL/IRIS Bearer token
            $table->string('fbr_di_seller_ntn')->nullable()->after('fbr_di_token');
            $table->string('fbr_di_seller_strn')->nullable()->after('fbr_di_seller_ntn');
            $table->string('fbr_di_pos_id')->nullable()->after('fbr_di_seller_strn');               // POS registration id
            $table->decimal('fbr_di_default_tax_rate', 5, 2)->default(0)->after('fbr_di_pos_id');
        });
    }

    public function down(): void
    {
        Schema::table('pos_settings', function (Blueprint $table) {
            $table->dropColumn([
                'fbr_di_enabled', 'fbr_di_environment', 'fbr_di_token',
                'fbr_di_seller_ntn', 'fbr_di_seller_strn', 'fbr_di_pos_id', 'fbr_di_default_tax_rate',
            ]);
        });
    }
};
