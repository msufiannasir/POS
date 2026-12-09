<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A bill the paired phone photographed + the AI read, pushed to the till for a chosen destination
 * (Quick Sale / Purchase / Estimate). The matching web page pulls the pending row and opens the
 * Bill Scanner review pre-filled with these items. Transient handoff (pruned), no money/stock here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_bill_pushes', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id')->index();
            $table->string('target', 20);                 // quick_sale | purchase | estimate
            $table->string('device_label')->nullable();
            $table->longText('items');                    // JSON [{name,qty,unit_price,discount,line_total,code?}]
            $table->string('status', 20)->default('pending')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_bill_pushes');
    }
};
