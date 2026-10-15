<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records cloud-origin stock changes into the `stock_movements` ledger so they flow DOWN
 * to the shops on the next sync:pull (applied as `qte = max(0, qte + delta)`, idempotent).
 *
 * ONLY deliberate central stock edits are recorded: the "Set stock to N" action and
 * adjustments created directly on the cloud. Per-shop transactions (sales/purchases) are
 * NOT recorded here — their stock is private to each shop and must never propagate between
 * shops. Everything no-ops unless SYNC_ROLE=cloud.
 */
class StockSync
{
    /** Only the central cloud server records deltas (a desktop owns its own stock). */
    public static function enabled(): bool
    {
        return config('sync.role') === 'cloud';
    }

    /**
     * Record a single signed delta for one product/warehouse (+in / -out).
     * Resolves the product's natural key (code) so the shop can match it regardless of id.
     */
    public static function recordDelta($companyId, $productId, $warehouseId, $variantId, float $delta, string $reason): void
    {
        if (!self::enabled() || $delta == 0.0 || !$companyId || !$productId || !$warehouseId) {
            return;
        }
        try {
            $code = DB::table('products')->where('id', $productId)->value('code');
            if ($code === null || $code === '') {
                return; // can't be resolved on the shop without a code — skip
            }
            DB::table('stock_movements')->insert([
                'movement_uuid'      => (string) Str::uuid(),
                'company_id'         => $companyId,
                'product_code'       => $code,
                'warehouse_id'       => $warehouseId,
                'product_variant_id' => $variantId ?: null,
                'delta'              => $delta,
                'reason'             => $reason,
                'created_at'         => now(),
            ]);
        } catch (\Throwable $e) {
            // ledger write must never break the stock change that triggered it
        }
    }

    /**
     * Snapshot current qte for the given products in a warehouse, keyed by "productId|variantId".
     * Used to diff an adjustment's net effect (handles add/remove/single/combo uniformly).
     */
    public static function snapshot($warehouseId, array $productIds): array
    {
        $map = [];
        if (!self::enabled() || empty($productIds) || !$warehouseId) {
            return $map;
        }
        try {
            $rows = DB::table('product_warehouse')
                ->where('warehouse_id', $warehouseId)
                ->whereIn('product_id', array_values(array_unique($productIds)))
                ->whereNull('deleted_at')
                ->get(['product_id', 'product_variant_id', 'qte']);
            foreach ($rows as $r) {
                $map[$r->product_id . '|' . ($r->product_variant_id ?: '')] = (float) $r->qte;
            }
        } catch (\Throwable $e) {
        }
        return $map;
    }

    /**
     * After an adjustment commits, diff the warehouse rows vs a prior snapshot and record a
     * movement for each net change. Correct for every adjustment type (add/remove/single/combo)
     * because it measures the actual qte deltas rather than re-deriving them.
     */
    public static function recordDiff($companyId, $warehouseId, array $before, array $productIds, string $reason): void
    {
        if (!self::enabled() || !$companyId || !$warehouseId) {
            return;
        }
        try {
            $rows = DB::table('product_warehouse')
                ->where('warehouse_id', $warehouseId)
                ->whereIn('product_id', array_values(array_unique($productIds)))
                ->whereNull('deleted_at')
                ->get(['product_id', 'product_variant_id', 'qte']);
            foreach ($rows as $r) {
                $k     = $r->product_id . '|' . ($r->product_variant_id ?: '');
                $delta = (float) $r->qte - (float) ($before[$k] ?? 0.0);
                if ($delta != 0.0) {
                    self::recordDelta($companyId, $r->product_id, $warehouseId, $r->product_variant_id, $delta, $reason);
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * The set of product ids an adjustment touches (its detail products + any combo components),
     * so snapshot()/recordDiff() cover component stock changes too.
     */
    public static function affectedProductIds(array $details): array
    {
        $ids = [];
        foreach ($details as $d) {
            $pid = $d['product_id'] ?? null;
            if (!$pid) {
                continue;
            }
            $ids[] = $pid;
            try {
                foreach (DB::table('combined_products')->where('product_id', $pid)->pluck('combined_product_id') as $cid) {
                    $ids[] = $cid;
                }
            } catch (\Throwable $e) {
            }
        }
        return array_values(array_unique($ids));
    }
}
