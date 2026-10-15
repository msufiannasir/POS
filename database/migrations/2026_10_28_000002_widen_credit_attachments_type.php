<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Widen credit_attachments.type from enum('sale','purchase') to a short string so it can also
 * hold per-PAYMENT proof types: 'sale_payment' and 'purchase_payment' (ref_id = payment id).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('credit_attachments')) {
            DB::statement("ALTER TABLE credit_attachments MODIFY COLUMN `type` VARCHAR(20) NOT NULL");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('credit_attachments')) {
            DB::statement("ALTER TABLE credit_attachments MODIFY COLUMN `type` ENUM('sale','purchase') NOT NULL");
        }
    }
};
