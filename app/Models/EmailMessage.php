<?php

namespace App\Models;

use App\Traits\BelongsToCompany;

use Illuminate\Database\Eloquent\Model;

class EmailMessage extends Model
{
    use BelongsToCompany;

    protected $table = 'email_messages';

    protected $fillable = [
        'subject','body'
    ];

}
