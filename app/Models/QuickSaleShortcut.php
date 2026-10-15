<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * A single Quick Sale shortcut override.
 *
 *   company override : company_id set, user_id NULL
 *   user override    : company_id set, user_id set
 *
 * BelongsToCompany applies the tenant global scope + auto-stamps company_id,
 * so all reads/writes stay within the current company by default. The
 * ShortcutService reads with explicit company_id filters (allCompanies) so
 * resolution is correct regardless of whether a tenant is bound yet.
 */
class QuickSaleShortcut extends Model
{
    use BelongsToCompany;

    protected $table = 'quick_sale_shortcuts';

    protected $fillable = [
        'company_id',
        'user_id',
        'action',
        'shortcut',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'user_id'    => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
