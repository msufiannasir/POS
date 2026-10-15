<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proof images for credit sales / credit purchases (e.g. a photo of the signed
 * udhaar slip showing the customer paid part and still owes the rest).
 * Multiple images per sale/purchase; tenant-scoped by company_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('credit_attachments')) {
            return;
        }
        Schema::create('credit_attachments', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('company_id')->index();
            $table->enum('type', ['sale', 'purchase']);
            $table->integer('ref_id');                 // sales.id or purchases.id
            $table->string('file_path');               // filename under public/images/credit_proofs
            $table->string('original_name')->nullable();
            $table->string('note', 500)->nullable();
            $table->integer('user_id')->nullable();    // who attached it
            $table->timestamps();
            $table->index(['company_id', 'type', 'ref_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_attachments');
    }
};
