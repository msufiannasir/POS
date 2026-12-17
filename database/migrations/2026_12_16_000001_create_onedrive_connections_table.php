<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stores the ONE platform OneDrive connection (central M365 Business account) that receives
 * per-shop backups. Tokens are encrypted at the model layer (see OneDriveConnection casts), so
 * even a DB dump never exposes usable credentials. A single active row is expected; keeping it a
 * table (not a config value) lets the super-admin connect/disconnect at runtime.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onedrive_connections', function (Blueprint $table) {
            $table->id();
            $table->string('account_email')->nullable();   // display: which MS account is linked
            $table->string('drive_id')->nullable();         // target drive id (resolved at connect)
            $table->text('access_token')->nullable();       // encrypted (short-lived Graph token)
            $table->text('refresh_token')->nullable();      // encrypted (long-lived; refreshes access)
            $table->timestamp('expires_at')->nullable();    // access-token expiry
            $table->string('root_folder')->default('TechsolsPOS');
            $table->unsignedBigInteger('connected_by')->nullable(); // super-admin user id
            $table->timestamp('connected_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onedrive_connections');
    }
};
