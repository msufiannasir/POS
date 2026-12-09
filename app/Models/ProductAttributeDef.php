<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * A shop-defined custom product attribute NAME (e.g. "Warranty", "Material"). The value is stored
 * per product in products.attributes (JSON). Company-scoped via BelongsToCompany.
 */
class ProductAttributeDef extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'name', 'position'];

    protected $casts = [
        'position' => 'integer',
    ];
}
