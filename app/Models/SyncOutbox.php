<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A single captured operation waiting to be pushed up to the cloud.
 * See database/migrations/..._create_sync_outbox_table.php and config/sync.php.
 */
class SyncOutbox extends Model
{
    protected $table = 'sync_outbox';
    protected $guarded = [];
    protected $casts = ['payload' => 'array'];

    /**
     * When TRUE, capture is suppressed even on a desktop install. Set during a LIVE->LOCAL
     * replay (a cloud-made txn being applied on the shop) so the replay does NOT re-queue the
     * txn to the outbox and bounce it back up to the cloud. Always reset in a finally block.
     */
    public static $suppressCapture = false;

    /** True only on a desktop install — the sole place that captures to the outbox. */
    public static function captureEnabled(): bool
    {
        return !self::$suppressCapture && config('sync.role') === 'desktop';
    }

    /**
     * Record one operation for later upstream sync. No-op on the cloud.
     *
     * @param  string      $entity   e.g. 'sale', 'sale_return', 'client'
     * @param  array       $payload  the exact body to replay on the cloud
     */
    public static function record(string $entity, array $payload, $companyId = null, $localId = null, $localRef = null, string $op = 'create'): ?self
    {
        if (!self::captureEnabled()) {
            return null;
        }

        $uuid = (string) Str::uuid();
        // Stamp the outbox uuid INTO the payload too, so the document the cloud creates
        // (sale/purchase store() both read $request->client_uuid) carries the SAME uuid as
        // this row. That gives later ops a stable cross-system key: a payment captured on the
        // desktop can point at its sale/purchase by this uuid and the cloud resolves the id.
        if (empty($payload['client_uuid'])) {
            $payload['client_uuid'] = $uuid;
        }

        return self::create([
            'entity'      => $entity,
            'op'          => $op,
            'client_uuid' => $uuid,
            'payload'     => $payload,
            'company_id'  => $companyId,
            'local_id'    => $localId,
            'local_ref'   => $localRef,
            'status'      => 'pending',
            'attempts'    => 0,
        ]);
    }

    /**
     * Queue an UPDATE/DELETE of a TRANSACTION (sale, purchase, return, quotation, adjustment,
     * transfer, expense, deposit) for upstream sync. Transactions have no natural key, so the
     * cloud target is found via the ORIGINAL create's remote_id (the cloud id, recorded when the
     * create synced). If the create hasn't synced yet there's nothing to target on the cloud —
     * skip (the edit/delete can't apply remotely until the create lands). No-op on the cloud.
     *
     * @param array $payload  for 'update' pass the new body (details resolved by code upstream);
     *                        for 'delete' pass [] — the cloud reverses stock from its own rows.
     */
    public static function captureTxnOp(string $entity, string $op, $localId, array $payload = []): ?self
    {
        if (!self::captureEnabled()) {
            return null;
        }
        $create = self::where('entity', $entity)->where('op', 'create')->where('local_id', $localId)
            ->orderByDesc('id')->first();
        if (!$create) {
            return null; // no create was ever captured → the cloud has no copy to edit/delete
        }
        // Fast path: the create already synced → stamp its cloud id now. Otherwise still queue the
        // op WITHOUT a target — sync:push's second pass resolves it once the create has synced
        // (this is what makes create+edit/delete while FULLY offline sync correctly).
        if (!empty($create->remote_id)) {
            $payload['target_id'] = $create->remote_id;
        }

        return self::record($entity, $payload, $create->company_id, $localId, $create->remote_ref, $op);
    }

    /**
     * Queue a DELETE of a master-data row for upstream sync. Captures the row's natural key
     * (code/name) so the cloud resolves the right record across id-spaces (the id differs there).
     * Call right after the soft-delete; the row still exists (deleted_at set) so the key reads.
     * No-op on the cloud.
     */
    public static function captureDelete(string $entity, $id): ?self
    {
        if (!self::captureEnabled()) {
            return null;
        }
        $mk = \App\Support\ProductResolver::masterKey($entity);
        if ($mk === null) {
            return null;
        }
        [$model, $col] = $mk;
        $row = $model::withoutGlobalScopes()->where('id', $id)->first();
        if (!$row) {
            return null;
        }

        return self::record($entity, ['id' => $id, $col => $row->{$col}], $row->company_id, $id, $row->{$col}, 'delete');
    }
}
