<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Phase 5 — a domain (subdomain of ours, or a client's own custom domain) that
 * maps an incoming request Host to a company (tenant). One company can have many.
 *
 * NOTE: intentionally NOT tenant-scoped (no BelongsToCompany) — it is looked up
 * by the ResolveTenantFromDomain middleware BEFORE any tenant is known.
 */
class CompanyDomain extends Model
{
    protected $fillable = [
        'company_id', 'domain', 'type', 'is_primary', 'verification_token', 'verified_at', 'ssl_status',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'is_primary' => 'boolean',
        'verified_at' => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }
}
