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
        // Subscription plan columns (migration 2026_12_04). Previously written only via guarded
        // raw updates; whitelisted here so the super-admin renew/extend/change-plan flows work.
        'plan', 'is_trial', 'subscription_ends_at', 'backup_mode', 'onedrive_folder',
        // Storage quota + seat limit (migration 2026_12_09, Phase 1). Nullable = inherit plan default.
        'storage_limit_mb', 'storage_used_mb', 'storage_calculated_at', 'seat_limit',
        // Last successful cloud contact (Phase 3 — expiry display / offline safety).
        'last_verified_at',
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
        'is_trial'      => 'boolean',
        'subscription_ends_at' => 'datetime',
        'storage_limit_mb' => 'integer',
        'storage_used_mb'  => 'integer',
        'storage_calculated_at' => 'datetime',
        'seat_limit'       => 'integer',
        'last_verified_at' => 'datetime',
    ];

    // ---------------- Plan + storage/seat resolution ----------------

    /** The plan definition (DB-backed via App\Support\Plans) for this company (falls back to basic). */
    public function planMeta(): array
    {
        $plans = \App\Support\Plans::all();
        $key   = $this->plan ?: 'basic';
        return $plans[$key] ?? ($plans['basic'] ?? []);
    }

    /** Effective storage limit in MB: per-shop override, else the plan's storage_gb, else 5 GB. */
    public function storageLimitMb(): int
    {
        if (!is_null($this->storage_limit_mb)) {
            return (int) $this->storage_limit_mb;
        }
        $gb = (int) ($this->planMeta()['storage_gb'] ?? 5);
        return $gb * 1024;
    }

    /** Effective seat limit: per-shop override, else the plan's seat_limit, else 1. */
    public function seatLimit(): int
    {
        if (!is_null($this->seat_limit)) {
            return (int) $this->seat_limit;
        }
        return (int) ($this->planMeta()['seat_limit'] ?? 1);
    }

    /** Users that count toward the seat limit: this company's real staff (non-super-admin, live). */
    public function userCount(): int
    {
        return (int) \App\Models\User::withoutGlobalScopes()
            ->where('company_id', $this->id)
            ->where('is_super_admin', 0)
            ->whereNull('deleted_at')
            ->count();
    }

    /** Seats still available under the plan (never negative — an over-limit shop shows 0, not -N). */
    public function remainingSeats(): int
    {
        return max(0, $this->seatLimit() - $this->userCount());
    }

    /**
     * Can this company add ANOTHER user under its plan? Grandfather-safe: a shop already AT or OVER
     * its limit (e.g. after a downgrade) keeps every existing user — this only governs NEW adds.
     */
    public function canAddUser(): bool
    {
        return $this->userCount() < $this->seatLimit();
    }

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
