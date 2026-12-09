<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A pending phone "Sell here" sale awaiting cashier approval (see the migration).
 * Company-scoped by explicit company_id (set on create / filtered on read) — not the global
 * tenant trait, so it stays simple for the cashier-facing endpoints.
 */
class MobileSaleRequest extends Model
{
    protected $fillable = [
        'company_id', 'device_id', 'device_label', 'warehouse_id', 'client_id',
        'payment_method', 'proof_path', 'discount', 'grand_total', 'items', 'status',
        'sale_id', 'approved_by', 'approved_at', 'reject_reason',
    ];

    protected $casts = [
        'discount'     => 'float',
        'grand_total'  => 'float',
        'approved_at'  => 'datetime',
    ];
}
