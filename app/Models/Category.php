<?php

namespace App\Models;

use App\Traits\BelongsToCompany;

use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    use BelongsToCompany;

    protected $dates = ['deleted_at'];

    protected $fillable = [
        'code', 'name',
    ];

}
