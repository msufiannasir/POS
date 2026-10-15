<?php

namespace App\Http\Controllers;

use App\Models\StockCount;
use App\Models\product_warehouse;
use App\Support\Tenant;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StockCountController extends BaseController
{
    //------------- Save a physical count (array of product counts) -------------\\
    public function store(Request $request)
    {
        $request->validate([
            'warehouse_id' => 'required',
            'items'        => 'required|array|min:1',
        ]);

        $wh   = $request->warehouse_id;
        $date = Carbon::now()->toDateString();
        $saved = 0;

        foreach ((array) $request->items as $item) {
            if (!isset($item['product_id']) || !isset($item['counted_qty'])) {
                continue;
            }
            $variantId = $item['product_variant_id'] ?? null;

            // Read the live system quantity for this product/warehouse.
            $system = (float) product_warehouse::where('warehouse_id', $wh)
                ->where('product_id', $item['product_id'])
                ->where('product_variant_id', $variantId)
                ->where('deleted_at', '=', null)
                ->value('qte');

            $counted  = (float) $item['counted_qty'];
            $variance = round($counted - $system, 4);

            StockCount::create([
                'user_id'            => Auth::id(),
                'warehouse_id'       => $wh,
                'product_id'         => $item['product_id'],
                'product_variant_id' => $variantId,
                'system_qty'         => $system,
                'counted_qty'        => $counted,
                'variance'           => $variance,
                'note'               => $item['note'] ?? null,
                'date'               => $date,
            ]);
            $saved++;
        }

        return response()->json(['success' => true, 'saved' => $saved]);
    }

    //------------- Recent counts (last 30 days) with mismatches first -------------\\
    public function index(Request $request)
    {
        $since = Carbon::now()->subDays(30)->toDateString();

        $rows = StockCount::query()
            ->leftJoin('products', 'products.id', '=', 'stock_counts.product_id')
            ->leftJoin('users', 'users.id', '=', 'stock_counts.user_id')
            ->where('stock_counts.deleted_at', '=', null)
            ->whereDate('stock_counts.created_at', '>=', $since)
            ->orderByRaw('ABS(stock_counts.variance) DESC')
            ->orderBy('stock_counts.id', 'desc')
            ->limit(200)
            ->get([
                'stock_counts.id', 'stock_counts.system_qty', 'stock_counts.counted_qty', 'stock_counts.variance',
                'stock_counts.created_at', 'stock_counts.note',
                'products.name as product', 'products.code as code', 'users.username as user',
            ]);

        return response()->json(['success' => true, 'counts' => $rows]);
    }
}
