<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keep the original scanned bill (image/PDF) for record-keeping, linked to the
 * transaction it became. Files are stored PRIVATELY (storage/app/bill_scans/),
 * not under public/, and served only through an authenticated, company-scoped
 * endpoint — so the raw bill is never exposed by a guessable public URL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_attachments', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id')->nullable()->index();
            // Which record the bill belongs to. 'pending' = scanned but not yet
            // attached to a saved record (linked once the sale/purchase/etc. is created).
            $table->string('record_type', 20)->default('pending'); // pending|sale|purchase|quotation|sale_return
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('file_path', 255);          // relative path under storage/app
            $table->string('original_name', 255)->nullable();
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->unsignedBigInteger('user_id')->nullable(); // who scanned it
            $table->timestamps();

            $table->index(['company_id', 'record_type', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_attachments');
    }
};
