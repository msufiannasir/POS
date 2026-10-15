<?php

namespace App\Support;

use App\Models\Product;

/**
 * Resolve a line's product_id to THIS company's canonical product id.
 *
 * Desktop and cloud assign product ids from independent auto-increment sequences (the
 * desktop even offsets its own new ids by +2,000,000,000), so an op captured on a desktop
 * and replayed on the cloud (quotation, purchase, return, adjustment, transfer, sale …)
 * carries a product_id that may not exist — or may mean a different product — on the cloud.
 * Products are unique per (company_id, code), so CODE is the stable cross-system key.
 *
 * No-op for a same-system op (the id already points at this company's product with this
 * code → one cheap lookup, returns unchanged), so it is safe on the live cloud and the
 * normal online path alike. Mirrors PosController::canonicalProductId (sales already use it).
 */
class ProductResolver
{
    /**
     * @param  int|null    $companyId  the op's company (the sync-token's company on replay)
     * @param  array       $line       a detail row; uses $line['product_id'] and $line['code']
     * @return int|null                the canonical product_id for $companyId
     */
    public static function canonical($companyId, array $line)
    {
        $pid  = $line['product_id'] ?? null;
        $code = $line['code'] ?? null;

        if (empty($code) || empty($companyId)) {
            return $pid;
        }

        $byId = Product::withoutGlobalScopes()->where('id', $pid)->first();
        if ($byId && (int) $byId->company_id === (int) $companyId && $byId->code === $code) {
            return $pid; // same-system op — id already correct, no remap
        }

        $byCode = Product::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->whereNull('deleted_at')
            ->value('id');

        return $byCode ?: $pid;
    }

    /**
     * Rewrite every line's product_id to $companyId's canonical id (by code). Used at the top
     * of a controller's store() so validation, detail inserts AND stock lookups all operate on
     * the right product on a desktop→cloud replay. No-op for a same-system op.
     */
    public static function remapDetails($companyId, $details)
    {
        if (empty($companyId) || !is_array($details)) {
            return $details;
        }
        foreach ($details as $k => $d) {
            if (is_array($d) && !empty($d['product_id'])) {
                $details[$k]['product_id'] = self::canonical($companyId, $d);
            }
        }

        return $details;
    }

    /**
     * Master-data entity => [Model, natural-key column]. The natural key is stable across the
     * desktop/cloud id-spaces, so it's how a round-tripped row is reconciled (pull) and how an
     * update op finds its target on the cloud (the id differs there).
     */
    public static function masterKey(string $entity): ?array
    {
        $m = [
            'product'  => [\App\Models\Product::class, 'code'],
            'client'   => [\App\Models\Client::class, 'code'],
            'supplier' => [\App\Models\Provider::class, 'code'],
            'category' => [\App\Models\Category::class, 'code'],
            'brand'    => [\App\Models\Brand::class, 'name'],
            'unit'     => [\App\Models\Unit::class, 'name'],
        ];
        return $m[$entity] ?? null;
    }

    /** Resolve a master-data row's id by its natural key within a company (null if not found). */
    public static function idByKey(string $entity, $companyId, $keyVal)
    {
        $mk = self::masterKey($entity);
        if ($mk === null || empty($companyId) || $keyVal === null || $keyVal === '') {
            return null;
        }
        [$model, $col] = $mk;

        return $model::withoutGlobalScopes()
            ->where('company_id', $companyId)->where($col, $keyVal)
            ->whereNull('deleted_at')->value('id');
    }

    /**
     * Resolve a Sale / Purchase id by its cross-system client_uuid (set by SyncOutbox::record).
     * Used by a replayed payment to find THIS company's document, since the referenced id was
     * assigned on the other system. Returns null when not found (payment can't be applied).
     */
    public static function saleIdByUuid($companyId, $uuid)
    {
        if (empty($uuid) || empty($companyId)) {
            return null;
        }
        $id = \App\Models\Sale::withoutGlobalScopes()
            ->where('company_id', $companyId)->where('client_uuid', $uuid)->value('id');
        if ($id) {
            return $id;
        }
        // Fallback for the DESKTOP: a shop sale's uuid often lives in the outbox, not on the row
        // (online sales get a row client_uuid of NULL but a uuid in sync_outbox). Resolve via it so
        // a cloud-made payment/return against that sale still finds the shop's local sale id.
        return \App\Models\SyncOutbox::where('entity', 'sale')->where('op', 'create')
            ->where('client_uuid', $uuid)->value('local_id');
    }

    public static function purchaseIdByUuid($companyId, $uuid)
    {
        if (empty($uuid) || empty($companyId)) {
            return null;
        }
        $id = \App\Models\Purchase::withoutGlobalScopes()
            ->where('company_id', $companyId)->where('client_uuid', $uuid)->value('id');
        if ($id) {
            return $id;
        }
        return \App\Models\SyncOutbox::where('entity', 'purchase')->where('op', 'create')
            ->where('client_uuid', $uuid)->value('local_id');
    }

    /**
     * Ensure each detail row carries its product CODE, so the op can be re-resolved by code
     * after it crosses to another id-space. Looked up by product_id when the client omitted it.
     * Used when capturing an op to the desktop outbox.
     */
    public static function enrichCodes($payload)
    {
        if (is_array($payload) && isset($payload['details']) && is_array($payload['details'])) {
            foreach ($payload['details'] as $k => $d) {
                if (is_array($d) && empty($d['code']) && !empty($d['product_id'])) {
                    $payload['details'][$k]['code'] = Product::withoutGlobalScopes()
                        ->where('id', $d['product_id'])->value('code');
                }
            }
        }

        return $payload;
    }
}
