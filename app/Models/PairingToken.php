<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One-time, short-lived token that pairs a phone to a shop (plan Phase 2).
 *
 * Deliberately NOT tenant-scoped (no BelongsToCompany): minting is done by a super-admin for a
 * chosen company, and redemption (POST /api/mobile/pair) is PUBLIC — the phone isn't authenticated
 * yet. Trust comes from the hashed, single-use, expiring token itself, not a tenant binding.
 */
class PairingToken extends Model
{
    protected $fillable = [
        'company_id', 'token_hash', 'lan_hint', 'device_label', 'created_by',
        'expires_at', 'used_at', 'used_by_device_id',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at'    => 'datetime',
    ];

    /** sha256 of the raw token — what we store/look up by (the raw value only lives in the QR). */
    public static function hashToken(string $raw): string
    {
        return hash('sha256', trim($raw));
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at && $this->expires_at->isFuture();
    }
}
