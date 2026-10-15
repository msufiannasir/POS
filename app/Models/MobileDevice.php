<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A phone paired to a shop (plan Phase 2). Records which company it's linked to, the identity it
 * authenticates as, and the Passport token id so the pairing can be revoked from the Sites panel.
 */
class MobileDevice extends Model
{
    protected $fillable = [
        'company_id', 'user_id', 'device_fingerprint', 'device_label',
        'oauth_token_id', 'status', 'paired_at', 'last_seen_at',
    ];

    protected $casts = [
        'paired_at'    => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }
}
