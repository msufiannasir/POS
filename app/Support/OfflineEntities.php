<?php

namespace App\Support;

use App\Http\Controllers\AdjustmentController;
use App\Http\Controllers\BrandsController;
use App\Http\Controllers\CategorieController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\DepositsController;
use App\Http\Controllers\ExpensesController;
use App\Http\Controllers\PaymentPurchasesController;
use App\Http\Controllers\PaymentSalesController;
use App\Http\Controllers\ProductsController;
use App\Http\Controllers\ProvidersController;
use App\Http\Controllers\PurchasesController;
use App\Http\Controllers\PurchasesReturnController;
use App\Http\Controllers\QuotationsController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\SalesReturnController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\UnitsController;
use Illuminate\Http\Request;

/**
 * Registry mapping an offline "entity" to the EXISTING controller store() that creates it.
 *
 * The generic offline replay (OfflineSyncController@sync_ops) looks the entity up here and
 * calls its store() with a rebuilt Request — reusing the online validation, tenant stamping
 * and side effects unchanged (the same approach PosController@sync_offline_sales uses for
 * create_pos_sale). Adding a new offline feature is a one-line entry here + a screen branch.
 *
 * Phase 1 is insert-only ('create'). Edits/deletes ('update'/'delete') come in Phase 3.
 */
class OfflineEntities
{
    /** entity => [ControllerClass, method] */
    public static function map(): array
    {
        return [
            'sale_return'      => [SalesReturnController::class, 'store'],
            'purchase_return'  => [PurchasesReturnController::class, 'store'],
            'quotation'        => [QuotationsController::class, 'store'],
            'adjustment'       => [AdjustmentController::class, 'store'],
            'transfer'         => [TransferController::class, 'store'],
            'expense'          => [ExpensesController::class, 'store'],
            'deposit'          => [DepositsController::class, 'store'],
            'sale_payment'     => [PaymentSalesController::class, 'store'],
            'purchase_payment' => [PaymentPurchasesController::class, 'store'],
            // Master data (Batch 6). Creating these offline yields a temp id on the device
            // that is remapped to the real id (below) once synced.
            'product'          => [ProductsController::class, 'store'],
            'client'           => [ClientController::class, 'store'],
            'supplier'         => [ProvidersController::class, 'store'],
            'category'         => [CategorieController::class, 'store'],
            'brand'            => [BrandsController::class, 'store'],
            'unit'             => [UnitsController::class, 'store'],
            // Sales & Purchases: created offline via the POS outbox; registered here so their
            // EDIT/DELETE also work offline through the generic update/destroy dispatch.
            'sale'             => [SalesController::class, 'store'],
            'purchase'         => [PurchasesController::class, 'store'],
            // Add Stock (products list ＋). NOT a store() — the create op calls add_stock().
            // Increment is safe under replay: the op-log dedups by client_uuid, so the same
            // queued add is never applied twice.
            'add_stock'        => [ProductsController::class, 'add_stock'],
            // Set Stock to N (products list). Replay-safe: applied as an absolute set, deduped by
            // client_uuid in the op-log so it's never applied twice.
            'set_stock'        => [ProductsController::class, 'set_stock'],
        ];
    }

    public static function supports(string $entity): bool
    {
        return array_key_exists($entity, self::map());
    }

    /**
     * The primary Eloquent model an entity's create() produces. Used to capture the real
     * new id after replay (for temp->real id remapping of master data). Null for entities
     * that don't need remapping (transactions reference existing rows).
     */
    public static function primaryModel(string $entity): ?string
    {
        $models = [
            'product'  => \App\Models\Product::class,
            'client'   => \App\Models\Client::class,
            'supplier' => \App\Models\Provider::class,
            'category' => \App\Models\Category::class,
            'brand'    => \App\Models\Brand::class,
            'unit'     => \App\Models\Unit::class,
            // Transactions too — so a create replayed via sync_ops records its new cloud id as
            // the outbox row's remote_id, which a later edit/delete uses to target it upstream.
            'purchase'         => \App\Models\Purchase::class,
            'sale_return'      => \App\Models\SaleReturn::class,
            'purchase_return'  => \App\Models\PurchaseReturn::class,
            'quotation'        => \App\Models\Quotation::class,
            'adjustment'       => \App\Models\Adjustment::class,
            'transfer'         => \App\Models\Transfer::class,
            'expense'          => \App\Models\Expense::class,
            'deposit'          => \App\Models\Deposit::class,
            'sale_payment'     => \App\Models\PaymentSale::class,
            'purchase_payment' => \App\Models\PaymentPurchase::class,
        ];
        return $models[$entity] ?? null;
    }

    /**
     * Apply an offline op through the entity's existing resource controller:
     *   create -> store($request)      update -> update($request, $id)     delete -> destroy($id)
     * Reuses the online validation/side-effects unchanged; last-write-wins for updates.
     */
    public static function apply(string $entity, string $op, Request $request, $targetId = null)
    {
        $class = self::map()[$entity][0];
        $ctrl  = app($class);

        if ($op === 'update') {
            return $ctrl->update($request, $targetId);
        }
        if ($op === 'delete') {
            return $ctrl->destroy($request, $targetId);
        }
        // create -> the entity's mapped method (usually store(), but e.g. add_stock() for stock).
        $method = self::map()[$entity][1] ?? 'store';
        return $ctrl->{$method}($request);
    }
}
