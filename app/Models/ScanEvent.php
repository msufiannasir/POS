<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A single queued scan for the live scan channel (plan Phase 3): the phone pushes one, the till
 * pulls and injects it into the open bill, then marks it consumed. Scoped manually by company_id.
 */
class ScanEvent extends Model
{
    protected $fillable = [
        'company_id', 'code', 'qty', 'op', 'status', 'device_id', 'bill_seq',
    ];
}
