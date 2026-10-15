<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Company extends Model
{
    use HasFactory, SoftDeletes;

    protected $dates = ['deleted_at'];

    protected $fillable = [
        'name', 'email', 'phone', 'country',
        'slug', 'is_active', 'trial_ends_at', 'plan_id', 'owner_user_id',
        'offline_enabled', 'require_activation', 'qr_token',
    ];

    // Desktop DB password: encrypted at rest; never in list/detail JSON (served by its own endpoint).
    protected $hidden = ['desktop_db_password'];

    protected $casts = [
        'desktop_db_password' => 'encrypted',
        'desktop_db_password_version' => 'integer',
        'desktop_db_password_applied_version' => 'integer',
        'desktop_db_password_applied_at' => 'datetime',
        'is_active'      => 'boolean',
        'offline_enabled' => 'boolean',
        'require_activation' => 'boolean',
        'trial_ends_at' => 'datetime',
        'plan_id'       => 'integer',
        'owner_user_id' => 'integer',
    ];

    /**
     * All users belonging to this company (tenant).
     */
    public function users()
    {
        return $this->hasMany(User::class);
    }

    /**
     * The company's owner/admin account.
     */
    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    // ---------------- Per-company feature access ----------------

    /**
     * Feature keys DISABLED for this company (rows in company_features).
     * Cached per request. Missing table (pre-migration) -> none disabled.
     */
    public function disabledFeatures(): array
    {
        static $cache = [];
        if (array_key_exists($this->id, $cache)) return $cache[$this->id];

        try {
            $rows = \Illuminate\Support\Facades\DB::table('company_features')
                ->where('company_id', $this->id)->pluck('feature')->all();
        } catch (\Throwable $e) {
            $rows = [];
        }
        return $cache[$this->id] = $rows;
    }

    /** Is a feature enabled for this company? (default: yes) */
    public function featureEnabled(string $feature): bool
    {
        return !in_array($feature, $this->disabledFeatures(), true);
    }

    /** The list of ENABLED feature keys (catalog minus disabled). */
    public function enabledFeatures(): array
    {
        $all = array_keys(config('features', []));
        return array_values(array_diff($all, $this->disabledFeatures()));
    }

    // ---------------- Customer self-scan QR (price-check) ----------------

    /**
     * This shop's QR token, minting one on first use. The raw token lives in the printed QR and in
     * the public price-check URL; it identifies only the shop. Super-admin "Regenerate" rotates it.
     */
    public function ensureQrToken(): string
    {
        if (empty($this->qr_token)) {
            $this->regenerateQrToken();
        }
        return $this->qr_token;
    }

    /** Rotate the QR token (invalidates the old printed QR). Returns the new raw token. */
    public function regenerateQrToken(): string
    {
        // Loop on the tiny chance of a unique collision.
        do {
            $token = Str::lower(Str::random(40));
        } while (static::withoutGlobalScopes()->where('qr_token', $token)->exists());

        $this->forceFill(['qr_token' => $token])->save();
        return $token;
    }

    /** Resolve a shop by its QR token (public, unscoped — there is no tenant in a customer request). */
    public static function resolveByQrToken(?string $token): ?self
    {
        $token = trim((string) $token);
        if ($token === '') return null;
        return static::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('qr_token', $token)->first();
    }
}
