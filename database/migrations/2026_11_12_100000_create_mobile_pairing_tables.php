<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mobile companion pairing (scanner app — plan Phase 2).
 *
 * A per-site QR carries a short-lived, one-time PAIRING TOKEN. The phone opens /m, posts that
 * token to POST /api/mobile/pair, and the cloud exchanges it for a company-scoped Passport token
 * (issued for the company's owner/service user) + a mobile_devices row so the phone is linked to
 * exactly one shop. Tokens are stored HASHED; the raw value lives only in the QR.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pairing_tokens', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('company_id')->index();
            $table->string('token_hash', 64)->unique();          // sha256 of the raw token
            $table->string('lan_hint', 64)->nullable();          // desktop LAN ip:port hint (Phase 3)
            $table->unsignedInteger('created_by')->nullable();    // user who minted it
            $table->timestamp('expires_at')->index();            // short TTL (minutes)
            $table->timestamp('used_at')->nullable();            // one-time: set when consumed
            $table->unsignedBigInteger('used_by_device_id')->nullable();
            $table->timestamps();
        });

        Schema::create('mobile_devices', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('company_id')->index();
            $table->unsignedInteger('user_id');                   // identity the phone authenticates as
            $table->string('device_fingerprint', 128)->nullable();
            $table->string('device_label', 120)->nullable();
            $table->string('oauth_token_id', 100)->nullable();    // Passport token id (for revoke)
            $table->string('status', 16)->default('active');      // active | revoked
            $table->timestamp('paired_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_devices');
        Schema::dropIfExists('pairing_tokens');
    }
};
