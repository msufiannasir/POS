<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Tags a transaction with WHERE it was born, for Live->Local sync.
 *
 * On the CLOUD, a txn with NO incoming client_uuid was created on the live site -> mint a uuid
 * and mark 'cloud' so it flows DOWN to the company's shops. A txn replayed UP from a device
 * carries that device's client_uuid -> mark 'desktop' (so a shop's own txn is never sent back to
 * it). On a desktop install it is always 'desktop'. Call on the model instance BEFORE ->save().
 */
class SyncStamp
{
    public static function origin($order, $request): void
    {
        $incoming = $request->client_uuid ?? null;
        if (config('sync.role') === 'cloud' && empty($incoming)) {
            $order->client_uuid = (string) Str::uuid();
            $order->sync_origin = 'cloud';
        } else {
            $order->client_uuid = $incoming;
            $order->sync_origin = 'desktop';
        }
    }
}
