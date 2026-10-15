<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * CLOUD-side down-sync queue (the mirror of the desktop's SyncOutbox).
 *
 * When a transaction is created ON the live site (sync_origin='cloud'), its EXACT create payload
 * is captured here. SyncController@pull serves these rows to the company's shops, which replay the
 * payload verbatim through sync_ops (deduped by client_uuid in offline_op_log, capture suppressed
 * so it never bounces back). Replaying the real payload — instead of reconstructing one — is what
 * keeps the stock effect identical to the live txn. No-op unless SYNC_ROLE=cloud.
 */
class CloudOutbox
{
    /**
     * Capture a cloud-made transaction for down-sync. Call right after $order->save() (inside the
     * txn). No-op unless this is the cloud AND the order was tagged cloud-origin by SyncStamp.
     * The product CODE is enriched into the detail lines so the shop resolves the right product
     * across id-spaces. Never throws (wrapped) — must not break the transaction that created it.
     */
    public static function capture(string $entity, $order, $request): void
    {
        try {
            if (config('sync.role') !== 'cloud') {
                return;
            }
            if (($order->sync_origin ?? null) !== 'cloud' || empty($order->client_uuid)) {
                return;
            }
            self::write($entity, $order->client_uuid, $order->company_id, ProductResolver::enrichCodes($request->all()));
        } catch (\Throwable $e) {
            // best-effort — never break the txn that created the row
        }
    }

    /**
     * Capture with an explicit uuid + already-built payload — for entities whose down-sync payload
     * needs cross-references the generic capture() can't infer (e.g. a payment carrying its
     * sale/purchase client_uuid so the shop can resolve the right parent). Cloud-only; never throws.
     */
    public static function captureRaw(string $entity, string $uuid, $companyId, array $payload): void
    {
        try {
            if (config('sync.role') !== 'cloud' || empty($uuid) || empty($companyId)) {
                return;
            }
            self::write($entity, $uuid, $companyId, $payload);
        } catch (\Throwable $e) {
        }
    }

    private static function write(string $entity, string $uuid, $companyId, array $payload): void
    {
        DB::table('cloud_outbox')->updateOrInsert(
            ['client_uuid' => $uuid],
            [
                'company_id' => $companyId,
                'entity'     => $entity,
                'op'         => 'create',
                'payload'    => json_encode($payload),
                'created_at' => now(),
            ]
        );
    }
}
