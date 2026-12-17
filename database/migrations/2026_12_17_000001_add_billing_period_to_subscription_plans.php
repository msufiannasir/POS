<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records whether a plan's price was entered monthly or yearly. price_monthly stays the normalized
 * per-month rate (so MRR/ARR math is unchanged) — billing_period just remembers how it was set, so
 * the editor can show the yearly amount back. hasColumn/hasTable-guarded for the desktop OTA migrator.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('subscription_plans')) return;
        Schema::table('subscription_plans', function (Blueprint $t) {
            if (!Schema::hasColumn('subscription_plans', 'billing_period')) {
                $t->string('billing_period', 16)->default('monthly')->after('price_monthly_usd');
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('subscription_plans') && Schema::hasColumn('subscription_plans', 'billing_period')) {
            Schema::table('subscription_plans', function (Blueprint $t) {
                $t->dropColumn('billing_period');
            });
        }
    }
};
