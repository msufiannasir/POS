<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class ActivityLog extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'user_id', 'action', 'entity', 'entity_id', 'description',
        'sensitive', 'meta', 'ip', 'company_id',
    ];

    /**
     * Record an activity. Swallows its own errors so a logging failure can NEVER
     * break the business action that triggered it (e.g. a sale delete). company_id
     * is auto-stamped by BelongsToCompany; user_id + ip are taken from the request.
     */
    public static function record($action, $description = null, $entity = null, $entityId = null, $sensitive = false, $meta = null)
    {
        try {
            static::create([
                'user_id'     => Auth::id(),
                'action'      => $action,
                'entity'      => $entity,
                'entity_id'   => $entityId,
                'description' => $description,
                'sensitive'   => $sensitive ? 1 : 0,
                'meta'        => $meta ? json_encode($meta) : null,
                'ip'          => request() ? request()->ip() : null,
            ]);
        } catch (\Throwable $e) {
            // Never let auditing break the primary action.
        }
    }
}
