<?php

namespace App\Models;

use App\Traits\BelongsToCompany;

use Illuminate\Database\Eloquent\Model;

class SMSMessage extends Model
{
    use BelongsToCompany;

    protected $table = 'sms_messages';

    protected $fillable = [
        'text','name'
    ];

}
