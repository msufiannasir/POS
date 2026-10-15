<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * A pre-allocated invoice number handed to a device for offline use.
 * Tenant-scoped: each company's reservations are isolated (criterion 10).
 */
class InvoiceNumberReservation extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'Ref', 'device_id', 'status', 'reserved_at', 'used_at',
    ];

    protected $casts = [
        'reserved_at' => 'datetime',
        'used_at' => 'datetime',
    ];
}
