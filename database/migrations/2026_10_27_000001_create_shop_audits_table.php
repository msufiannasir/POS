<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shop Audit: a saved periodic "audit session" for a shop. One row = one audit the owner ran,
 * bundling stock/cash/dues/discounts/slow-stock/staff-activity into summary figures + a JSON
 * snapshot of the detail lists, with a health score. Lets the shop file audits and compare over
 * time. Guarded with hasTable so DesktopMigrator can apply it over OTA; syncs like other tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shop_audits')) {
            return;
        }

        Schema::create('shop_audits', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();   // who ran the audit
            $table->string('ref')->nullable();                   // friendly audit number (SA_1001)
            $table->date('audit_date')->nullable();
            $table->unsignedInteger('period_days')->default(30); // lookback window used

            // Cash
            $table->double('counted_cash', 15, 2)->nullable();
            $table->double('expected_cash', 15, 2)->nullable();
            $table->double('cash_diff', 15, 2)->nullable();

            // Money owed
            $table->double('customer_dues', 15, 2)->default(0);
            $table->double('supplier_payables', 15, 2)->default(0);

            // Discounts
            $table->double('discount_threshold', 15, 2)->nullable();
            $table->unsignedInteger('big_discount_count')->default(0);
            $table->double('big_discount_total', 15, 2)->default(0);

            // Stock health
            $table->unsignedInteger('slow_days')->nullable();
            $table->unsignedInteger('slow_stock_count')->default(0);
            $table->unsignedInteger('low_stock_count')->default(0);

            // Staff activity
            $table->unsignedInteger('staff_actions_count')->default(0);

            // Result
            $table->unsignedInteger('score')->default(0);         // 0-100 health score
            $table->string('status')->default('ok');             // ok | attention
            $table->text('notes')->nullable();
            $table->longText('data')->nullable();                // JSON snapshot of section detail lists

            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_audits');
    }
};
