<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FBR Invoice section for receipts (DISPLAY / manual — NOT a live FBR integration). The shop turns
 * it on in POS Settings and types its registration number; the receipt then shows an "FBR Invoice #"
 * (reg number + the bill's number) with an optional QR + barcode + verification text. It prints the
 * FBR-style block but is NOT connected to FBR's system, so the number does not verify on TaxAsaan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_settings', function (Blueprint $table) {
            $table->tinyInteger('fbr_enabled')->default(0)->after('invoice_paper_size');
            $table->string('fbr_reg_number')->nullable()->after('fbr_enabled');
            $table->text('fbr_verify_text')->nullable()->after('fbr_reg_number');
            $table->tinyInteger('fbr_show_qr')->default(1)->after('fbr_verify_text');
            $table->tinyInteger('fbr_show_barcode')->default(1)->after('fbr_show_qr');
        });
    }

    public function down(): void
    {
        Schema::table('pos_settings', function (Blueprint $table) {
            $table->dropColumn(['fbr_enabled', 'fbr_reg_number', 'fbr_verify_text', 'fbr_show_qr', 'fbr_show_barcode']);
        });
    }
};
