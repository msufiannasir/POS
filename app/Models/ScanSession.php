<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Till heartbeat for the live scan channel (plan Phase 3). Tells the phone a till is open for a
 * company (and which bill is active). Scoped manually by company_id — all callers are authenticated.
 */
class ScanSession extends Model
{
    protected $fillable = [
        'company_id', 'user_id', 'bill_label', 'warehouse_id', 'last_seen_at',
    ];

    protected $casts = [
        'last_seen_at' => 'datetime',
    ];

    /** A till counts as "open" if it heartbeat within this window. */
    public const FRESH_SECONDS = 20;
}
