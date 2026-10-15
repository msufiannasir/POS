<?php

namespace App\Models;

use App\Traits\BelongsToCompany;

use Illuminate\Database\Eloquent\Model;

class ProductVariant extends Model
{
    use BelongsToCompany;

    protected $table = 'product_variants';

    protected $fillable = [
        'product_id', 'name', 'qty','cost','price','wholesale_price','wholesale_qty','code','image'
    ];

    protected $casts = [
        'product_id' => 'integer',
        'qty' => 'double',
        'cost' => 'double',
        'price' => 'double',
        'wholesale_price' => 'double',
        'wholesale_qty' => 'double',
    ];

}
