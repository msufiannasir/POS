<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A phone-scanned bill handed to the till for a chosen destination (see the migration). */
class MobileBillPush extends Model
{
    protected $fillable = ['company_id', 'target', 'device_label', 'items', 'status', 'bill_scan_id'];
}
