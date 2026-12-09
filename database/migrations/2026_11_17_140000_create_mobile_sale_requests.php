<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pending "Sell here" sales from a paired phone, awaiting cashier approval.
 *
 * When the `mobile_sale_approval` feature is ON, a phone checkout does NOT create a sale — it drops
 * a row here (status=pending). The cashier approves it in the "Mobile Sale" tab, which replays it
 * through the normal POS sale pipeline (stock + payment) and links `sale_id`. Reject = discard.
 * Nothing touches inventory until approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_sale_requests', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('device_id')->nullable();   // which paired phone
            $table->string('device_label')->nullable();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('payment_method', 40)->default('cash');
            $table->decimal('discount', 12, 2)->default(0);        // bill-level flat discount
            $table->decimal('grand_total', 14, 2)->default(0);     // payable at submit time (display)
            $table->longText('items');                             // JSON [{code,qty,name,price}]
            $table->string('status', 20)->default('pending')->index();  // pending|approved|rejected|processing
            $table->unsignedBigInteger('sale_id')->nullable();     // set on approval
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('reject_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_sale_requests');
    }
};
