<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class StockCount extends Model
{
    use SoftDeletes, BelongsToCompany;

    protected $fillable = [
        'user_id', 'warehouse_id', 'product_id', 'product_variant_id',
        'system_qty', 'counted_qty', 'variance', 'note', 'date', 'company_id',
    ];

    protected $dates = ['date', 'deleted_at'];
}
