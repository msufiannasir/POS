<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CashRegister extends Model
{
    use SoftDeletes, BelongsToCompany;

    protected $fillable = [
        'user_id', 'warehouse_id', 'status', 'opened_at', 'opening_cash',
        'closed_at', 'cash_sales', 'expected_cash', 'counted_cash', 'variance',
        'note', 'company_id',
    ];

    protected $dates = ['opened_at', 'closed_at', 'deleted_at'];
}
