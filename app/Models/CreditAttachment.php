<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Traits\BelongsToCompany;

class CreditAttachment extends Model
{
    use BelongsToCompany;

    protected $table = 'credit_attachments';

    protected $fillable = [
        'company_id', 'type', 'ref_id', 'file_path', 'original_name', 'note', 'user_id',
    ];
}
