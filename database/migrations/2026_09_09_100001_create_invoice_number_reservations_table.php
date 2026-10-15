<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice-number pre-allocation — the reservation ledger.
 *
 * A device reserves a block of real invoice numbers while online; each reserved
 * number lives here as `reserved` until an offline sale consumes it (`used`).
 * UNIQUE (company_id, Ref) is the hard guarantee a number is reserved only once
 * (also makes concurrent reservation requests collision-safe). Guarded/additive.
 */
class CreateInvoiceNumberReservationsTable extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('invoice_number_reservations')) {
            Schema::create('invoice_number_reservations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('Ref')->index();
                $table->string('device_id')->nullable()->index();
                $table->string('status')->default('reserved'); // reserved | used | expired
                $table->timestamp('reserved_at')->nullable();
                $table->timestamp('used_at')->nullable();
                $table->timestamps();
                $table->unique(['company_id', 'Ref'], 'inr_company_ref_unique');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('invoice_number_reservations');
    }
}
