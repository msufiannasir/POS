<?php

namespace App\Models;

use App\Traits\BelongsToCompany;

use Illuminate\Database\Eloquent\Model;

class Brand extends Model
{
    use BelongsToCompany;

    protected $dates = ['deleted_at'];

    protected $fillable = [
        'name', 'description', 'image', 'category_id',
    ];

    // Many-to-many relationship with categories
    public function categories()
    {
        return $this->belongsToMany(Category::class, 'brand_category', 'brand_id', 'category_id');
    }
}
