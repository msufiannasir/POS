<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Adjustment;
use App\Models\AdjustmentDetail;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Client;
use App\Models\Currency;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PaymentPurchase;
use App\Models\PaymentSale;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\product_warehouse;
use App\Models\Provider;
use App\Models\Purchase;
use App\Models\PurchaseDetail;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnDetails;
use App\Models\Quotation;
use App\Models\QuotationDetail;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleReturn;
use App\Models\SaleReturnDetails;
use App\Models\Transfer;
use App\Models\TransferDetail;
use App\Models\Unit;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Full offline snapshot — the whole tenant's operational data as ONE JSON payload.
 *
 * The device fetches this while ONLINE and stores it locally (IndexedDB) so every read
 * screen (lists, product info, recent transactions, report inputs) can be shown while
 * OFFLINE from a single "as-of-last-online" data store. It complements the write path
 * (offline outbox → /offline/sync_ops); this is the read/show side the user asked for.
 *
 * SECURITY: every query runs through the BelongsToCompany global scope, so a company only
 * ever gets its OWN rows — the snapshot can never contain another tenant's data. Master
 * data is returned in full; high-volume transactions are bounded to the most recent
 * `limit` rows (default 1000) per table with their line items, so the payload stays sane.
 */
class OfflineSnapshotController extends BaseController
{
    public function full_snapshot(Request $request)
    {
        // Same permission gate as the POS bootstrap — anyone who can run the POS may
        // cache their own tenant's data for offline viewing.
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        // limit=0 (or "all" / missing / negative) means NO cap — return the COMPLETE history so
        // the whole site works offline. A positive limit still bounds the payload when wanted.
        $rawLimit = $request->query('limit', 0);
        $noLimit  = ($rawLimit === null || $rawLimit === '' ||
                     strtolower((string) $rawLimit) === 'all' || (int) $rawLimit <= 0);
        $limit    = (int) $rawLimit;

        // Fetching the ENTIRE history can be heavy — give the request room so a large tenant
        // doesn't time out or hit the default memory ceiling while building one big JSON.
        if ($noLimit) {
            @set_time_limit(300);
            @ini_set('memory_limit', '1024M');
        }

        // Transaction headers (newest first), tenant-scoped. No cap when $noLimit.
        $recent = function ($model) use ($limit, $noLimit) {
            $q = $model::orderBy('id', 'desc');
            return $noLimit ? $q->get() : $q->limit($limit)->get();
        };
        // Line items. When unbounded, fetch them ALL directly (whereIn on every header id would
        // build a giant IN clause); otherwise fetch only those tied to the included headers.
        $detailsFor = function ($model, $fk, $ids) use ($noLimit) {
            if ($noLimit) {
                return $model::get();
            }
            return $ids->isEmpty()
                ? collect([])
                : $model::whereIn($fk, $ids)->get();
        };

        // ---- Transaction headers (bounded) + their aligned line items ----
        $sales           = $recent(Sale::class);
        $purchases       = $recent(Purchase::class);
        $saleReturns     = $recent(SaleReturn::class);
        $purchaseReturns = $recent(PurchaseReturn::class);
        $quotations      = $recent(Quotation::class);
        $adjustments     = $recent(Adjustment::class);
        $transfers       = $recent(Transfer::class);

        return response()->json([
            'success'      => true,
            'generated_at' => Carbon::now()->toIso8601String(),
            'limit'        => $noLimit ? 'all' : $limit,
            'stale_notice' => 'Offline snapshot — data is as of the last time this device was online.',

            // ---- Master / reference data (FULL) ----
            'warehouses'         => Warehouse::where('deleted_at', null)->get(),
            'clients'            => Client::where('deleted_at', null)->get(),
            'suppliers'          => Provider::where('deleted_at', null)->get(),
            'categories'         => Category::where('deleted_at', null)->get(),
            'brands'             => Brand::where('deleted_at', null)->get(),
            'units'              => Unit::where('deleted_at', null)->get(),
            'accounts'           => Account::where('deleted_at', null)->get(),
            'currencies'         => Currency::all(),
            'expense_categories' => ExpenseCategory::where('deleted_at', null)->get(),
            'products'           => Product::where('deleted_at', null)->get(),
            'product_variants'   => ProductVariant::all(),
            'stock'              => product_warehouse::where('deleted_at', null)->get(),

            // ---- Transactions (recent, headers + line items) ----
            'sales'                    => $sales,
            'sale_details'             => $detailsFor(SaleDetail::class, 'sale_id', $sales->pluck('id')),
            'purchases'                => $purchases,
            'purchase_details'         => $detailsFor(PurchaseDetail::class, 'purchase_id', $purchases->pluck('id')),
            'sale_returns'             => $saleReturns,
            'sale_return_details'      => $detailsFor(SaleReturnDetails::class, 'sale_return_id', $saleReturns->pluck('id')),
            'purchase_returns'         => $purchaseReturns,
            'purchase_return_details'  => $detailsFor(PurchaseReturnDetails::class, 'purchase_return_id', $purchaseReturns->pluck('id')),
            'quotations'               => $quotations,
            'quotation_details'        => $detailsFor(QuotationDetail::class, 'quotation_id', $quotations->pluck('id')),
            'adjustments'              => $adjustments,
            'adjustment_details'       => $detailsFor(AdjustmentDetail::class, 'adjustment_id', $adjustments->pluck('id')),
            'transfers'                => $transfers,
            'transfer_details'         => $detailsFor(TransferDetail::class, 'transfer_id', $transfers->pluck('id')),

            // ---- Money movements (recent) ----
            'expenses'          => $recent(Expense::class),
            'deposits'          => $recent(Deposit::class),
            'payment_sales'     => $recent(PaymentSale::class),
            'payment_purchases' => $recent(PaymentPurchase::class),
        ]);
    }
}
