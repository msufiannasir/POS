<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A phone "Sell here" sale can carry an OPTIONAL payment-proof photo (e.g. an Easypaisa/JazzCash
 * screenshot). When Mobile Sale approval is ON the sale isn't created until the cashier approves,
 * so the proof is saved as a file now and its path parked here — then attached to the real sale
 * (as a CreditAttachment) on approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobile_sale_requests', function (Blueprint $table) {
            $table->string('proof_path')->nullable()->after('payment_method');
        });
    }

    public function down(): void
    {
        Schema::table('mobile_sale_requests', function (Blueprint $table) {
            $table->dropColumn('proof_path');
        });
    }
};
