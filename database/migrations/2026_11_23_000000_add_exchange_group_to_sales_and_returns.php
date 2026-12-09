<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unified Return & Exchange — link column.
 *
 * An "exchange" is composed of a Sale Return (items coming back) + a new Sale
 * (replacement / additional items) + one net settlement, all created in a single
 * atomic transaction by ExchangeController@store. This nullable UUID stamps BOTH
 * documents with the same value so they can be shown together on one combined
 * receipt and grouped in reporting. NULL for every normal (non-exchange) sale and
 * return, so nothing about existing behaviour changes.
 *
 * Purely additive + hasColumn-guarded so the desktop OTA migrator (DesktopMigrator)
 * can safely re-apply it over an update. No column is altered or dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sales') && !Schema::hasColumn('sales', 'exchange_group')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->char('exchange_group', 36)->nullable()->index()->after('Ref');
            });
        }

        if (Schema::hasTable('sale_returns') && !Schema::hasColumn('sale_returns', 'exchange_group')) {
            Schema::table('sale_returns', function (Blueprint $table) {
                $table->char('exchange_group', 36)->nullable()->index()->after('Ref');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales') && Schema::hasColumn('sales', 'exchange_group')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn('exchange_group');
            });
        }

        if (Schema::hasTable('sale_returns') && Schema::hasColumn('sale_returns', 'exchange_group')) {
            Schema::table('sale_returns', function (Blueprint $table) {
                $table->dropColumn('exchange_group');
            });
        }
    }
};
