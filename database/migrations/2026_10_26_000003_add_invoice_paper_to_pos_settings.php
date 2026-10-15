<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice Paper Setting (MVP): let each shop choose the printed receipt format.
 *  - invoice_paper_size: 'A4' (full invoice, the existing design) | '80mm' | '58mm' (thermal).
 *    Defaults to 'A4' so existing shops keep their current printout until they opt in.
 *  - print_font_size: 'small' | 'normal' | 'large' (thermal legibility).
 * Guarded with hasColumn so DesktopMigrator can re-apply it over OTA. Syncs to desktops with
 * the rest of pos_settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('pos_settings', 'invoice_paper_size')) {
                $table->string('invoice_paper_size')->default('A4')->after('products_per_page');
            }
            if (!Schema::hasColumn('pos_settings', 'print_font_size')) {
                $table->string('print_font_size')->default('normal')->after('invoice_paper_size');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pos_settings', function (Blueprint $table) {
            foreach (['invoice_paper_size', 'print_font_size'] as $col) {
                if (Schema::hasColumn('pos_settings', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
