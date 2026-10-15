<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Mobile activity monitor row (plan: Settings → Mobile Activity). Written by the mobile endpoints
 * when a paired phone adds a product, makes a sale, or sends/removes an item to the till. Scoped
 * manually by company_id (all callers are authenticated). Best-effort: logging never breaks an action.
 */
class MobileActivity extends Model
{
    protected $table = 'mobile_activity_logs';

    protected $fillable = [
        'company_id', 'device_id', 'device_label', 'type', 'title', 'detail', 'amount',
    ];

    protected $casts = ['amount' => 'decimal:2'];

    /** Resolve the phone (mobile_devices row) behind the current Bearer token, if any. */
    public static function deviceFor(Request $request): ?MobileDevice
    {
        try {
            $tokenId = optional(optional($request->user())->token())->id;
            if (!$tokenId) return null;
            return MobileDevice::where('oauth_token_id', $tokenId)->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Record one action; never throws. */
    public static function record(int $companyId, ?MobileDevice $device, string $type, string $title, ?string $detail = null, $amount = null): void
    {
        try {
            self::create([
                'company_id'   => $companyId,
                'device_id'    => $device ? $device->id : null,
                'device_label' => $device ? ($device->device_label ?: 'Phone') : 'Phone',
                'type'         => $type,
                'title'        => mb_substr((string) $title, 0, 190),
                'detail'       => $detail !== null ? mb_substr((string) $detail, 0, 190) : null,
                'amount'       => $amount,
            ]);
        } catch (\Throwable $e) { /* logging is best-effort */ }
    }
}
