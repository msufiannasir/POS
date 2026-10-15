<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A per-site, per-device license key. See the create_license_keys_table migration for the model.
 *
 * NOTE: deliberately NOT scoped by BelongsToCompany — the device-facing activate/check endpoints
 * look a key up by its company (resolved from the sync token) with explicit where() clauses, and
 * the super-admin manages keys across companies. All queries here pass company_id explicitly.
 */
class LicenseKey extends Model
{
    protected $fillable = [
        'company_id', 'key', 'status', 'device_fingerprint', 'device_label',
        'activated_at', 'last_seen_at', 'blocked_at', 'created_by', 'notes',
    ];

    protected $casts = [
        'company_id'   => 'integer',
        'created_by'   => 'integer',
        'activated_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'blocked_at'   => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Generate a formatted, human-readable key: ABCD-EFGH-JKLM-NPQR (Crockford-ish alphabet,
     * no 0/O/1/I to avoid read-aloud confusion). Guaranteed unique against existing rows.
     */
    public static function generateUniqueKey(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // 32 chars, no O/0/I/1
        do {
            $groups = [];
            for ($g = 0; $g < 4; $g++) {
                $s = '';
                for ($i = 0; $i < 4; $i++) {
                    $s .= $alphabet[random_int(0, strlen($alphabet) - 1)];
                }
                $groups[] = $s;
            }
            $key = implode('-', $groups);
        } while (static::where('key', $key)->exists());

        return $key;
    }

    /** Normalize a user-entered key: trim, upper-case, strip spaces (keep dashes). */
    public static function normalize(?string $raw): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $raw));
    }
}
