<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Models\PurchaseDetail;
use App\Models\product_warehouse;
use App\Support\Tenant;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ReorderController extends BaseController
{
    //------------- Smart reorder suggestions (velocity-based) -------------\\
    // Triggers when a product is at/below its reorder level OR will run out within
    // `cover_days` at its recent sales rate. Suggested qty = enough to cover `cover_days`
    // of sales (or reach the reorder level), minus what's on hand.
    public function suggestions(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Purchase::class);

        $coverDays = max(1, (int) $request->get('cover_days', 21));
        $velDays   = 30;   // window to measure how fast each product sells
        $since     = Carbon::now()->subDays($velDays)->toDateString();

        // On-hand stock per product (managed, summed across warehouses) + cost/alert.
        $stock = product_warehouse::query()
            ->join('products', 'product_warehouse.product_id', '=', 'products.id')
            ->where('product_warehouse.manage_stock', true)
            ->where('product_warehouse.deleted_at', '=', null)
            ->where('products.deleted_at', '=', null)
            ->groupBy('product_warehouse.product_id')
            ->select('product_warehouse.product_id',
                DB::raw('SUM(product_warehouse.qte) as qte'),
                DB::raw('MAX(products.name) as name'),
                DB::raw('MAX(products.code) as code'),
                DB::raw('MAX(products.cost) as cost'),
                DB::raw('MAX(products.stock_alert) as stock_alert'))
            ->get();

        if ($stock->isEmpty()) {
            return response()->json(['success' => true, 'cover_days' => $coverDays, 'count' => 0, 'items' => []]);
        }

        // Units sold per product over the velocity window.
        $sold = DB::table('sale_details as sd')
            ->join('sales as s', 's.id', '=', 'sd.sale_id')
            ->where('s.company_id', Tenant::id())
            ->where('s.deleted_at', '=', null)
            ->where('s.statut', 'completed')
            ->whereDate('s.date', '>=', $since)
            ->whereIn('sd.product_id', $stock->pluck('product_id')->all())
            ->select('sd.product_id', DB::raw('SUM(sd.quantity) as qty'))
            ->groupBy('sd.product_id')
            ->get()->keyBy('product_id');

        $items = [];
        foreach ($stock as $s) {
            $qte       = (float) $s->qte;
            $alert     = (float) $s->stock_alert;
            $soldQty   = (float) (optional($sold->get($s->product_id))->qty ?? 0);
            $dailyRate = $soldQty / $velDays;
            $daysLeft  = $dailyRate > 0 ? ($qte / $dailyRate) : null;   // null = not selling

            $belowAlert = $alert > 0 && $qte <= $alert;
            $lowByRate  = $dailyRate > 0 && $qte < ($dailyRate * $coverDays);
            if (!$belowAlert && !$lowByRate) {
                continue;   // healthy stock — no suggestion
            }

            // Target = cover the next `coverDays` of sales, but at least the reorder level.
            $target    = max(ceil($dailyRate * $coverDays), $alert);
            $suggested = max(1, (int) ceil($target - $qte));

            $items[] = [
                'id'         => $s->product_id,
                'name'       => $s->name,
                'code'       => $s->code,
                'qte'        => $qte,
                'alert'      => $alert,
                'cost'       => (float) $s->cost,
                'sold_30d'   => $soldQty,
                'daily_rate' => round($dailyRate, 2),
                'days_left'  => $daysLeft !== null ? round($daysLeft, 1) : null,
                'suggested'  => $suggested,
                'out'        => $qte <= 0,
            ];
        }

        // Most urgent first (soonest to run out; never-selling low-stock after).
        usort($items, function ($a, $b) {
            $ad = $a['days_left'] === null ? PHP_INT_MAX : $a['days_left'];
            $bd = $b['days_left'] === null ? PHP_INT_MAX : $b['days_left'];
            return $ad <=> $bd;
        });

        return response()->json([
            'success'    => true,
            'cover_days' => $coverDays,
            'count'      => count($items),
            'items'      => array_slice($items, 0, 200),
        ]);
    }

    //------------- Create a draft purchase order from selected items -------------\\
    public function createPurchase(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Purchase::class);

        $request->validate([
            'provider_id'  => 'required',
            'warehouse_id' => 'required',
            'items'        => 'required|array|min:1',
        ]);

        $id = \DB::transaction(function () use ($request) {
            $grand = 0;
            $lines = [];
            foreach ((array) $request->items as $it) {
                if (empty($it['product_id']) || empty($it['quantity'])) {
                    continue;
                }
                $qty  = (float) $it['quantity'];
                $cost = (float) ($it['cost'] ?? 0);
                $total = $qty * $cost;
                $grand += $total;
                $lines[] = ['product_id' => $it['product_id'], 'quantity' => $qty, 'cost' => $cost, 'total' => $total];
            }

            // Set attributes directly (not mass-assignment): user_id/company_id are not in
            // $fillable, and company_id is stamped by the BelongsToCompany hook on save().
            $purchase = new Purchase();
            $purchase->date           = Carbon::now();
            $purchase->Ref            = app('App\Http\Controllers\PurchasesController')->getNumberOrder();
            $purchase->provider_id    = $request->provider_id;
            $purchase->warehouse_id   = $request->warehouse_id;
            $purchase->tax_rate       = 0;
            $purchase->TaxNet         = 0;
            $purchase->discount       = 0;
            $purchase->shipping       = 0;
            $purchase->GrandTotal     = $grand;
            $purchase->statut         = 'pending';   // draft PO — does NOT add stock until "received"
            $purchase->payment_statut = 'unpaid';
            $purchase->paid_amount    = 0;
            $purchase->user_id        = Auth::id();
            $purchase->notes          = 'Auto reorder suggestion';
            $purchase->save();

            foreach ($lines as $l) {
                $pd = new PurchaseDetail();
                $pd->purchase_id     = $purchase->id;
                $pd->product_id      = $l['product_id'];
                $pd->cost            = $l['cost'];
                $pd->quantity        = $l['quantity'];
                $pd->total           = $l['total'];
                $pd->TaxNet          = 0;
                $pd->tax_method      = '1';
                $pd->discount        = 0;
                $pd->discount_method = '2';
                $pd->save();
            }

            return $purchase->id;
        }, 10);

        \App\Models\ActivityLog::record('purchase.reorder', 'Created reorder purchase order #' . $id, 'purchase', $id, false);

        return response()->json(['success' => true, 'id' => $id]);
    }
}
