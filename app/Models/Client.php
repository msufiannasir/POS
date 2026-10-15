<?php

namespace App\Models;

use App\Traits\BelongsToCompany;

use Illuminate\Database\Eloquent\Model;

class Client extends Model
{
    use BelongsToCompany;


    protected $dates = ['deleted_at'];

    protected $fillable = [
        'name', 'customer_type', 'code', 'adresse', 'email', 'phone', 'country', 'city','tax_number'

    ];

    protected $casts = [
        'code' => 'integer',
    ];
}
