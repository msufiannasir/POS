<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\PaymentSale;
use App\Models\PaymentSaleReturns;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleReturn;
use App\Models\SaleReturnDetails;
use App\Models\Unit;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Unified Return & Exchange.
 *
 * ONE screen / ONE atomic action that can, against an existing sale:
 *   - take items BACK (a Sale Return — stock added back), and/or
 *   - sell replacement / additional items (a new Sale — stock removed), and
 *   - settle the single NET money difference.
 *
 * Composed from the two documents the system already understands — a SaleReturn and
 * a Sale — created together in ONE DB::transaction and linked by a shared
 * `exchange_group` uuid. The original sale is never edited.
 *
 * SETTLEMENT — the returned goods' value is applied to the new sale as a NON-CASH
 * "return credit" tender (standard retail exchange), so a fully-covered bill reads as
 * PAID instead of a misleading "partial / due":
 *
 *   R = returned value, N = new-items value, credit = min(R, N)
 *     New sale paid = credit (return credit) + cash collected  → PAID when it reaches N
 *     Return  paid  = credit (applied to the sale) + cash refunded → settled when it reaches R
 *     Only the NET cash moves the account: (+cashCollect) when N>R, (−cashRefund) when R>N
 *
 * Example: return 200 + buy 300 → credit 200 applied to the 300 sale, customer pays the
 * 100 cash → the new sale shows PAID (200 credit + 100 cash) and the return shows settled.
 *
 * Reuses the hardened invariants of the normal paths: server-recomputed line totals,
 * a locked atomic oversell guard, stock floored at 0, explicit company_id on bulk
 * inserts, and the cash refund capped at what was actually paid on the parent sale.
 */
class ExchangeController extends BaseController
{
    public function store(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);
        $this->authorizeForUser($request->user('api'), 'create', SaleReturn::class);

        $request->validate([
            'client_id'    => 'required',
            'warehouse_id' => 'required',
        ]);

        $returnLines = array_values(array_filter(
            (array) $request->input('return.details', []),
            fn ($l) => (float) ($l['quantity'] ?? 0) > 0
        ));
        $saleLines = array_values((array) $request->input('sale.details', []));

        if (empty($returnLines) && empty($saleLines)) {
            return response()->json([
                'success' => false,
                'message' => 'Nothing to process — add items to return and/or new items to sell.',
            ], 422);
        }

        \App\Support\Tenant::ensureBoundFromWarehouse($request->warehouse_id);

        $group        = (string) Str::uuid();
        $settleDir    = (string) $request->input('settlement.direction', 'none'); // collect | refund | none
        $settleAmt    = max(0.0, (float) $request->input('settlement.amount', 0));
        $settleMethod = (string) ($request->input('settlement.method') ?: 'cash');
        $settleAcc    = $request->input('settlement.account_id') ?: null;

        try {
            $result = \DB::transaction(function () use (
                $request, $group, $returnLines, $saleLines, $settleDir, $settleAmt, $settleMethod, $settleAcc
            ) {
                // Build both documents (no money yet) — RETURN first so stock is added back before
                // the sale removes it (the add-before-remove order the cloud↔desktop replay relies on).
                $return = ! empty($returnLines) ? $this->createReturn($request, $group, $returnLines) : null;
                $sale   = ! empty($saleLines)   ? $this->createSale($request, $group, $saleLines)     : null;

                // Settle the net holistically: apply the return credit to the sale + move the net cash.
                $money = $this->settleExchange($request, $sale, $return, $settleDir, $settleAmt, $settleMethod, $settleAcc);

                // Down-sync the return (cloud→desktop) with its now-final settled payload.
                if ($return) {
                    \App\Support\CloudOutbox::capture('sale_return', $return,
                        $this->returnLegRequest($request, $group, $returnLines, $money['cash_refund'], $settleMethod, $settleAcc));
                }

                return [
                    'return_id'      => $return ? $return->id : null,
                    'sale_id'        => $sale ? $sale->id : null,
                    'exchange_group' => $group,
                    'return_ref'     => $return ? $return->Ref : null,
                    'sale_ref'       => $sale ? $sale->Ref : null,
                    'sale_grand'     => $sale ? (float) $sale->GrandTotal : 0,
                    'sale_paid'      => $sale ? (float) $sale->paid_amount : 0,
                    'return_grand'   => $return ? (float) $return->GrandTotal : 0,
                    'credit_applied' => $money['credit_applied'],
                    'cash_collected' => $money['cash_collect'],
                    'cash_refund'    => $money['cash_refund'],
                ];
            }, 10);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'Exchange failed.',
            ], 422);
        }

        return response()->json(['success' => true] + $result);
    }

    /* =====================================================================
     |  NET SETTLEMENT — return credit applied to the sale + net cash moved.
     * ===================================================================== */
    private function settleExchange(Request $request, ?Sale $sale, ?SaleReturn $return, string $dir, float $settleAmt, string $method, $accountId): array
    {
        $R = $return ? (float) $return->GrandTotal : 0.0;
        $N = $sale ? (float) $sale->GrandTotal : 0.0;

        $credit    = min($R, $N);          // return value applied to the new sale (non-cash tender)
        $excess    = max(0.0, $R - $N);    // return value beyond the new sale → refundable in cash
        $shortfall = max(0.0, $N - $R);    // new-sale value beyond the credit → collectable from customer

        $cashCollect = 0.0;
        $cashRefund  = 0.0;
        if ($dir === 'collect') {
            $cashCollect = min($settleAmt, $shortfall);
        } elseif ($dir === 'refund') {
            // Never refund more cash than the excess, nor more than was actually paid on the parent sale.
            $parentPaid = $request->sale_id ? (float) (Sale::where('id', $request->sale_id)->value('paid_amount') ?? 0) : $R;
            $cashRefund = min($settleAmt, $excess, $parentPaid);
        }

        // ---- New sale tenders: return credit (no account move) + cash collected (account +) ----
        if ($sale) {
            if ($credit > 0)      $this->recordSaleTender($sale, $credit, 'return credit', null);
            if ($cashCollect > 0) $this->recordSaleTender($sale, $cashCollect, $method, $accountId);
            $paid = round($credit + $cashCollect, 2);
            $sale->paid_amount    = $paid;
            $sale->payment_statut = ($N - $paid <= 0.009) ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid');
            $sale->save();
        }

        // ---- Return tenders: credit applied to the sale (no account move) + cash refunded (account −) ----
        if ($return) {
            if ($credit > 0)     $this->recordReturnTender($return, $credit, 'return credit', null);
            if ($cashRefund > 0) $this->recordReturnTender($return, $cashRefund, $method, $accountId);
            $paid = round($credit + $cashRefund, 2);
            $return->paid_amount    = $paid;
            $return->payment_statut = ($R - $paid <= 0.009) ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid');
            $return->save();
        }

        return ['credit_applied' => round($credit, 2), 'cash_collect' => round($cashCollect, 2), 'cash_refund' => round($cashRefund, 2)];
    }

    /** A payment toward the new sale. account_id null = non-cash "return credit" tender (no balance change). */
    private function recordSaleTender(Sale $sale, float $amount, string $method, $accountId): void
    {
        PaymentSale::create([
            'sale_id'    => $sale->id,
            'account_id' => $accountId ?: null,
            'Ref'        => app('App\Http\Controllers\PaymentSalesController')->getNumberOrder(),
            'date'       => Carbon::now(),
            'Reglement'  => $method,
            'montant'    => $amount,
            'change'     => 0,
            'notes'      => 'Exchange ' . $sale->Ref,
            'user_id'    => Auth::user()->id,
        ]);
        if ($accountId && Account::where('id', $accountId)->exists()) {
            $acc = Account::find($accountId);
            $acc->update(['balance' => $acc->balance + $amount]);   // cash IN
        }
    }

    /** A settlement on the return. account_id null = credit applied to the sale (no cash); else cash refunded out. */
    private function recordReturnTender(SaleReturn $return, float $amount, string $method, $accountId): void
    {
        $pay = new PaymentSaleReturns;
        $pay->sale_return_id = $return->id;
        $pay->account_id     = $accountId ?: null;
        $pay->Ref            = app('App\Http\Controllers\PaymentSaleReturnsController')->getNumberOrder();
        $pay->date           = $return->date;
        $pay->Reglement      = $method;
        $pay->montant        = $amount;
        $pay->change         = 0;
        $pay->notes          = ($accountId ? 'Refund on exchange ' : 'Applied to exchange ') . $return->Ref;
        $pay->user_id        = Auth::user()->id;
        $pay->save();
        if ($accountId && Account::where('id', $accountId)->exists()) {
            $acc = Account::find($accountId);
            $acc->update(['balance' => $acc->balance - $amount]);   // cash OUT
        }
    }

    /* =====================================================================
     |  RETURN leg — header + details + stock-back (NO settlement here).
     * ===================================================================== */
    private function createReturn(Request $request, string $group, array $lines): SaleReturn
    {
        $grand = 0.0;
        foreach ($lines as $l) {
            $grand += $this->recomputeLineTotal($l);
        }
        $grand = round($grand, 2);

        $order = new SaleReturn;
        \App\Support\SyncStamp::origin($order, $request);   // offline uuid + cloud/desktop origin tag
        $order->date           = $request->date ?: Carbon::now()->toDateString();
        $order->Ref            = app('App\Http\Controllers\SalesReturnController')->getNumberOrder();
        $order->exchange_group = $group;
        $order->client_id      = $request->client_id;
        $order->sale_id        = $request->sale_id;
        $order->warehouse_id   = $request->warehouse_id;
        $order->tax_rate       = 0;
        $order->TaxNet         = 0;
        $order->discount       = 0;
        $order->shipping       = 0;
        $order->GrandTotal     = $grand;
        $order->statut         = 'received';
        $order->payment_statut = 'unpaid';
        $order->notes          = $request->input('return.notes');
        $order->user_id        = Auth::user()->id;
        $order->save();

        $details = [];
        foreach ($lines as $value) {
            $unit = Unit::where('id', $value['sale_unit_id'] ?? null)->first();

            $details[] = [
                'company_id'         => $order->company_id,
                'sale_return_id'     => $order->id,
                'quantity'           => $value['quantity'],
                'price'              => $value['Unit_price'],
                'sale_unit_id'       => $value['sale_unit_id'] ?? null,
                'TaxNet'             => $value['tax_percent'] ?? 0,
                'tax_method'         => $value['tax_method'] ?? '1',
                'discount'           => $value['discount'] ?? 0,
                'discount_method'    => $value['discount_Method'] ?? '2',
                'product_id'         => $value['product_id'],
                'product_variant_id' => $value['product_variant_id'] ?? null,
                'total'              => $this->recomputeLineTotal($value),
                'imei_number'        => $value['imei_number'] ?? null,
            ];

            // Add stock back (1:1 fallback when a product has no sale unit, so exchange is symmetric
            // with the sale path — the plain SalesReturnController requires a unit and would skip here).
            $pw = product_warehouse::whereNull('deleted_at')
                ->where('warehouse_id', $order->warehouse_id)
                ->where('product_id', $value['product_id'])
                ->where('product_variant_id', $value['product_variant_id'] ?? null)
                ->first();
            if ($pw) {
                if ($unit && $unit->operator == '/') {
                    $pw->qte += $value['quantity'] / $unit->operator_value;
                } elseif ($unit) {
                    $pw->qte += $value['quantity'] * $unit->operator_value;
                } else {
                    $pw->qte += $value['quantity'];
                }
                $pw->save();
            }
        }
        SaleReturnDetails::insert($details);

        return $order;
    }

    /* =====================================================================
     |  SALE leg — header + details + stock-out (NO settlement here).
     * ===================================================================== */
    private function createSale(Request $request, string $group, array $lines): Sale
    {
        $serverLineSum = 0.0;
        foreach ($lines as $l) {
            $serverLineSum += $this->recomputeLineTotal($l);
        }

        $saleIn   = (array) $request->input('sale', []);
        $discPct  = min(max((float) ($saleIn['discount_percentage'] ?? 0), 0), 100);
        $discAmt  = max((float) ($saleIn['discount'] ?? 0), 0) + ($serverLineSum * $discPct / 100);
        $afterDisc = max($serverLineSum - $discAmt, 0);
        $taxAmt   = ($afterDisc * ((float) ($saleIn['tax_rate'] ?? 0)) / 100) + max((float) ($saleIn['tax_amount'] ?? 0), 0);
        $shipping = (float) ($saleIn['shipping'] ?? 0);
        $serverGrand = round($afterDisc + $taxAmt + $shipping, 2);

        $clientGrand = (float) ($saleIn['GrandTotal'] ?? $serverGrand);
        if ($clientGrand < 0 || abs($clientGrand - $serverGrand) > 2.0) {
            throw ValidationException::withMessages([
                'GrandTotal' => 'New-items total mismatch: expected ' . round($serverGrand, 2) . ' but received ' . round($clientGrand, 2) . '.',
            ]);
        }

        $order = new Sale;
        $order->is_pos         = 1;
        $order->date           = Carbon::now();
        $order->Ref            = app('App\Http\Controllers\SalesController')->getNumberOrder();
        $order->exchange_group = $group;
        if (config('sync.role') === 'cloud' && empty($request->client_uuid)) {
            $order->client_uuid = (string) Str::uuid();
            $order->sync_origin = 'cloud';
        } else {
            $order->client_uuid = $request->client_uuid;
            $order->sync_origin = 'desktop';
        }
        $order->client_id           = $request->client_id;
        $order->warehouse_id        = $request->warehouse_id;
        $order->tax_rate            = $saleIn['tax_rate'] ?? 0;
        $order->TaxNet              = $saleIn['TaxNet'] ?? 0;
        $order->discount            = $saleIn['discount'] ?? 0;
        $order->discount_percentage = $saleIn['discount_percentage'] ?? 0;
        $order->shipping            = $shipping;
        $order->GrandTotal          = $serverGrand;
        $order->notes               = $saleIn['notes'] ?? null;
        $order->customer_name       = $saleIn['customer_name'] ?? null;
        $order->customer_phone      = $saleIn['customer_phone'] ?? null;
        $order->customer_address    = $saleIn['customer_address'] ?? null;
        $order->note                = $saleIn['note'] ?? null;
        $order->statut              = 'completed';
        $order->payment_statut      = 'unpaid';
        $order->user_id             = Auth::user()->id;
        $order->save();

        $this->storeSaleDetails($order, $lines);

        return $order;
    }

    /**
     * Insert new-sale lines and decrement warehouse stock. Mirrors
     * PosController::store_sale_details with enforceStock=true.
     */
    private function storeSaleDetails(Sale $order, array $lines): void
    {
        $rows = [];
        foreach ($lines as $value) {
            $unit = Unit::where('id', $value['sale_unit_id'] ?? null)->first();

            $prodCompany = Product::withoutGlobalScopes()->where('id', $value['product_id'])->value('company_id');
            if ($prodCompany !== null && (int) $prodCompany !== (int) $order->company_id) {
                throw ValidationException::withMessages([
                    'product' => 'A product in these new items does not belong to your company and cannot be sold.',
                ]);
            }

            $lineTotal = $this->recomputeLineTotal($value);
            $rows[] = [
                'company_id'         => $order->company_id,
                'date'               => Carbon::now(),
                'sale_id'            => $order->id,
                'sale_unit_id'       => $value['sale_unit_id'] ?? null,
                'quantity'           => $value['quantity'],
                'product_id'         => $value['product_id'],
                'product_variant_id' => $value['product_variant_id'] ?? null,
                'total'              => $lineTotal,
                'price'              => $value['Unit_price'],
                'TaxNet'             => $value['tax_percent'] ?? 0,
                'tax_method'         => $value['tax_method'] ?? '1',
                'discount'           => $value['discount'] ?? 0,
                'discount_method'    => $value['discount_Method'] ?? '2',
                'imei_number'        => $value['imei_number'] ?? null,
                'keep_stock'         => ! empty($value['keep_stock']) ? 1 : 0,
            ];

            $pw = product_warehouse::where('warehouse_id', $order->warehouse_id)
                ->where('product_id', $value['product_id'])
                ->where('product_variant_id', $value['product_variant_id'] ?? null)
                ->lockForUpdate()
                ->first();

            if ($pw && empty($value['keep_stock'])) {
                $change = ($unit && $unit->operator == '/')
                    ? $value['quantity'] / $unit->operator_value
                    : ($unit ? $value['quantity'] * $unit->operator_value : $value['quantity']);

                if ($change - $pw->qte > 1e-6) {
                    $pname = ! empty($value['name']) ? $value['name'] : ('Product #' . $value['product_id']);
                    throw ValidationException::withMessages([
                        'stock' => 'Not enough stock for "' . $pname . '" (available ' . $pw->qte . ').',
                    ]);
                }

                $pw->qte = max(0, $pw->qte - $change);
                $pw->save();
            }
        }

        SaleDetail::insert($rows);
    }

    //------ Authoritative per-line total — identical formula to PosController -----------------
    private function recomputeLineTotal($value): float
    {
        $price      = (float) ($value['Unit_price'] ?? $value['price'] ?? 0);
        $qty        = (float) ($value['quantity'] ?? 0);
        $taxPct     = (float) ($value['tax_percent'] ?? 0);
        $taxMethod  = (string) ($value['tax_method'] ?? '1');
        $disc       = (float) ($value['discount'] ?? 0);
        $discMethod = (string) ($value['discount_Method'] ?? ($value['discount_method'] ?? '2'));

        $discPerUnit = ($discMethod === '1') ? ($price * $disc / 100) : $disc;
        if ($discPerUnit < 0) $discPerUnit = 0;
        if ($discPerUnit > $price) $discPerUnit = $price;

        $base = $price - $discPerUnit;
        $lineTotal = ($taxMethod === '2') ? ($qty * $base) : ($qty * $base * (1 + $taxPct / 100));
        return round($lineTotal, 2);
    }

    /** Build a sale_return-shaped request for the down-sync payload (so a shop replays it cleanly). */
    private function returnLegRequest(Request $request, string $group, array $lines, float $refundAmt, string $method, $accountId): Request
    {
        $details = array_map(function ($l) {
            return [
                'quantity'           => $l['quantity'],
                'Unit_price'         => $l['Unit_price'],
                'sale_unit_id'       => $l['sale_unit_id'] ?? null,
                'tax_percent'        => $l['tax_percent'] ?? 0,
                'tax_method'         => $l['tax_method'] ?? '1',
                'discount'           => $l['discount'] ?? 0,
                'discount_Method'    => $l['discount_Method'] ?? '2',
                'product_id'         => $l['product_id'],
                'product_variant_id' => $l['product_variant_id'] ?? null,
                'subtotal'           => $this->recomputeLineTotal($l),
                'imei_number'        => $l['imei_number'] ?? null,
                'code'               => $l['code'] ?? null,
            ];
        }, $lines);

        $payload = [
            'date'            => $request->date ?: Carbon::now()->toDateString(),
            'exchange_group'  => $group,
            'client_id'       => $request->client_id,
            'sale_id'         => $request->sale_id,
            'warehouse_id'    => $request->warehouse_id,
            'tax_rate'        => 0, 'TaxNet' => 0, 'discount' => 0, 'shipping' => 0,
            'statut'          => 'received',
            'notes'           => $request->input('return.notes'),
            'details'         => $details,
        ];
        if ($refundAmt > 0) {
            $payload['refund'] = ['amount' => $refundAmt, 'method' => $method, 'account_id' => $accountId];
        }

        return new Request($payload);
    }
}
