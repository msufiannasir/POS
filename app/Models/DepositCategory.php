<?php

namespace App\Models;

use App\Traits\BelongsToCompany;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DepositCategory extends Model
{
    use BelongsToCompany;

    use HasFactory;


    protected $dates = ['deleted_at'];

    protected $fillable = [
        'title','created_at', 'updated_at', 'deleted_at'
    ];

}
