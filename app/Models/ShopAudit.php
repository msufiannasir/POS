<?php

namespace App\Models;

use App\Traits\BelongsToCompany;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ShopAudit extends Model
{
    use BelongsToCompany;
    use SoftDeletes;

    protected $dates = ['deleted_at'];

    protected $fillable = [
        'company_id', 'user_id', 'ref', 'audit_date', 'period_days',
        'counted_cash', 'expected_cash', 'cash_diff',
        'customer_dues', 'supplier_payables',
        'discount_threshold', 'big_discount_count', 'big_discount_total',
        'slow_days', 'slow_stock_count', 'low_stock_count',
        'staff_actions_count', 'score', 'status', 'notes', 'data',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
        'period_days' => 'integer',
        'counted_cash' => 'double',
        'expected_cash' => 'double',
        'cash_diff' => 'double',
        'customer_dues' => 'double',
        'supplier_payables' => 'double',
        'discount_threshold' => 'double',
        'big_discount_count' => 'integer',
        'big_discount_total' => 'double',
        'slow_days' => 'integer',
        'slow_stock_count' => 'integer',
        'low_stock_count' => 'integer',
        'staff_actions_count' => 'integer',
        'score' => 'integer',
        // JSON snapshot of the detail lists per section.
        'data' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo('App\Models\User');
    }
}
