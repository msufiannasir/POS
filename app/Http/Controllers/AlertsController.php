<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Sale;
use App\Models\product_warehouse;
use App\Support\Tenant;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;

class AlertsController extends BaseController
{
    //------------- Daily Alerts bundle (plane1.md Q5, Phase 1) -------------\\
    // One call returns the four alert blocks that reuse data we already have:
    //   reorder (low stock) · customer dues (udhaar) · discount outliers · slow-movers.
    // Each block = a count/summary + the top N rows for the drill-down. Thresholds are
    // query params (no alert_settings table yet): slow_days, discount_pct.
    public function daily(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Sale::class);

        $slowDays   = max(1, (int) $request->get('slow_days', 30));
        $discPct    = max(0, (float) $request->get('discount_pct', 15));
        $windowDays = 30;   // recency window for discount outliers
        $limit      = 8;    // top rows per card

        return response()->json([
            'success'           => true,
            'yesterday_sale'    => $this->yesterdaySale(),
            'reorder'           => $this->reorder($limit),
            'dues'              => $this->dues($limit),
            'top_profit'        => $this->topProfit($windowDays, $limit),
            'discount_outliers' => $this->discountOutliers($discPct, $windowDays, $limit),
            'unusual_returns'   => $this->unusualReturns($windowDays, $limit),
            'cash_mismatch'     => $this->cashMismatch($limit),
            'staff_activity'    => $this->staffActivity($limit),
            'stock_changes'     => $this->stockChanges(20),
            'stock_mismatch'    => $this->stockMismatch($limit),
            'slow_movers'       => $this->slowMovers($slowDays, $limit),
            'mobile_activity'   => $this->mobileActivity(),
        ]);
    }

    //------------- Stock changes by staff (who changed a product's quantity, old → new) -------------\\
    // Sourced from the 'stock.change' activity written by ProductsController set_stock/add_stock.
    private function stockChanges($limit)
    {
        if (!\Schema::hasTable('activity_logs')) {
            return ['count' => 0, 'window_days' => 7, 'rows' => []];
        }
        $since = Carbon::now()->subDays(7);
        $rows = DB::table('activity_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.company_id', Tenant::id())
            ->where('a.action', 'stock.change')
            ->where('a.created_at', '>=', $since)
            ->orderByDesc('a.id')
            ->limit($limit)
            ->get(['a.description', 'a.meta', 'a.created_at', 'u.username as user']);

        $out = [];
        foreach ($rows as $r) {
            $m = $r->meta ? json_decode($r->meta, true) : [];
            $out[] = [
                'user'        => $r->user ?: '—',
                'description' => $r->description,
                'old'         => isset($m['old']) ? (float) $m['old'] : null,
                'new'         => isset($m['new']) ? (float) $m['new'] : null,
                'delta'       => isset($m['delta']) ? (float) $m['delta'] : null,
                'when'        => (string) $r->created_at,
            ];
        }
        return ['count' => count($out), 'window_days' => 7, 'rows' => $out];
    }

    //------------- Bell badge: count of recent stock changes made by OTHER staff (notify the admin) -------------\\
    public function stockChangesCount(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Sale::class);
        if (!\Schema::hasTable('activity_logs')) {
            return response()->json(['count' => 0]);
        }
        $me    = optional($request->user('api'))->id;
        $since = Carbon::now()->subHours(24);
        $count = DB::table('activity_logs')
            ->where('company_id', Tenant::id())
            ->where('action', 'stock.change')
            ->where('created_at', '>=', $since)
            ->when($me, fn($q) => $q->where('user_id', '!=', $me))   // don't notify the admin of their own edits
            ->count();
        return response()->json(['count' => $count]);
    }

    //------------- Sales channel + mobile activity (phones vs the site/till) -------------\\
    // Shows, for TODAY and the last 7 days: how many items/bills the phones scanned to the till,
    // how many "Sell here" sales the phones completed (count + value), and how much was sold on the
    // SITE till (= all completed sales minus the mobile ones). Sourced from mobile_activity_logs
    // (written by the phone endpoints) + the sales table. All company-scoped.
    private function mobileActivity()
    {
        $hasMobile = \Schema::hasTable('mobile_activity_logs');
        $cid    = Tenant::id();
        $today  = Carbon::today()->toDateString();
        $week   = Carbon::now()->subDays(7)->toDateString();

        // ---- mobile events (scans / bills / sell-here sales) from the phone activity log ----
        $scanItems = ['today' => 0, 'week' => 0];
        $scanBills = ['today' => 0, 'week' => 0];
        $mobileSales = ['today' => ['count' => 0, 'total' => 0.0], 'week' => ['count' => 0, 'total' => 0.0]];
        if ($hasMobile) {
            $cnt = function ($type, $since) use ($cid) {
                return (int) DB::table('mobile_activity_logs')->where('company_id', $cid)
                    ->where('type', $type)->whereDate('created_at', '>=', $since)->count();
            };
            $scanItems = ['today' => $cnt('scan_add', $today), 'week' => $cnt('scan_add', $week)];
            $scanBills = ['today' => $cnt('bill_scan', $today), 'week' => $cnt('bill_scan', $week)];
            $sale = function ($since) use ($cid) {
                $r = DB::table('mobile_activity_logs')->where('company_id', $cid)->where('type', 'sale')
                    ->whereDate('created_at', '>=', $since)
                    ->selectRaw('COUNT(*) as c, COALESCE(SUM(amount),0) as t')->first();
                return ['count' => (int) $r->c, 'total' => round((float) $r->t, 2)];
            };
            $mobileSales = ['today' => $sale($today), 'week' => $sale($week)];
        }

        // ---- all completed sales on the shop (site + mobile), from the sales table ----
        $allSale = function ($since) use ($cid) {
            $r = DB::table('sales')->where('company_id', $cid)->whereNull('deleted_at')
                ->where('statut', 'completed')->whereDate('date', '>=', $since)
                ->selectRaw('COUNT(*) as c, COALESCE(SUM(GrandTotal),0) as t')->first();
            return ['count' => (int) $r->c, 'total' => round((float) $r->t, 2)];
        };
        $totalToday = $allSale($today);
        $totalWeek  = $allSale($week);

        // ---- site till sales = all sales MINUS the mobile "Sell here" sales (never below 0) ----
        $site = function ($total, $mobile) {
            return [
                'count' => max(0, $total['count'] - $mobile['count']),
                'total' => round(max(0, $total['total'] - $mobile['total']), 2),
            ];
        };

        return [
            'enabled'      => $hasMobile,
            'scan_items'   => $scanItems,                         // items scanned to the till from phones
            'scan_bills'   => $scanBills,                         // bills photographed + pushed from phones
            'mobile_sales' => $mobileSales,                       // phone "Sell here" sales (count + value)
            'site_sales'   => ['today' => $site($totalToday, $mobileSales['today']), 'week' => $site($totalWeek, $mobileSales['week'])],
            'total_sales'  => ['today' => $totalToday, 'week' => $totalWeek],
        ];
    }

    //------------- #2 Stock mismatch: recent physical counts vs system -------------\\
    private function stockMismatch($limit)
    {
        if (!\Schema::hasTable('stock_counts')) {
            return ['count' => 0, 'window_days' => 7, 'items' => []];
        }

        $since = Carbon::now()->subDays(7)->toDateString();

        $rows = DB::table('stock_counts as sc')
            ->leftJoin('products as p', 'p.id', '=', 'sc.product_id')
            ->where('sc.company_id', Tenant::id())
            ->where('sc.deleted_at', '=', null)
            ->whereDate('sc.created_at', '>=', $since)
            ->whereRaw('ABS(sc.variance) > 0.0001')
            ->orderByRaw('ABS(sc.variance) DESC')
            ->get(['sc.id', 'sc.system_qty', 'sc.counted_qty', 'sc.variance', 'sc.created_at', 'p.name as product', 'p.code as code']);

        $items = $rows->take($limit)->map(function ($r) {
            return [
                'id'       => $r->id,
                'product'  => $r->product,
                'code'     => $r->code,
                'system'   => (float) $r->system_qty,
                'counted'  => (float) $r->counted_qty,
                'variance' => (float) $r->variance,
                'at'       => $r->created_at,
            ];
        });

        return [
            'count'       => $rows->count(),
            'window_days' => 7,
            'items'       => $items->values(),
        ];
    }

    //------------- #5 Staff activity: sensitive actions summarised PER USER -------------\\
    // One row per staff member (not per action) so it stays clean with many users: each
    // shows a total + a short breakdown (e.g. "4 deleted sales · 1 big discount"). Full
    // per-action detail lives on the Activity Log screen.
    private function staffActivity($limit)
    {
        if (!\Schema::hasTable('activity_logs')) {
            return ['count' => 0, 'users' => 0, 'window_days' => 7, 'by_user' => []];
        }

        $since = Carbon::now()->subDays(7)->toDateString();

        $rows = DB::table('activity_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.company_id', Tenant::id())
            ->where('a.sensitive', 1)
            ->whereDate('a.created_at', '>=', $since)
            ->get(['a.action', 'a.user_id', 'u.username as user']);

        // [singular, plural] so the breakdown reads "1 deleted sale" / "3 deleted sales".
        $labels = [
            'sale.delete'      => ['deleted sale', 'deleted sales'],
            'sale.restore'     => ['restored sale', 'restored sales'],
            'discount.large'   => ['big discount', 'big discounts'],
            'customer.delete'  => ['deleted customer', 'deleted customers'],
            'product.delete'   => ['deleted product', 'deleted products'],
            'purchase.delete'  => ['deleted purchase', 'deleted purchases'],
            'purchase.reorder' => ['reorder PO', 'reorder POs'],
        ];

        $byUser = [];
        foreach ($rows as $r) {
            $uid = $r->user_id ?: 0;
            if (!isset($byUser[$uid])) {
                $byUser[$uid] = ['user_id' => $r->user_id, 'user' => $r->user ?: '—', 'total' => 0, 'actions' => []];
            }
            $byUser[$uid]['total']++;
            $byUser[$uid]['actions'][$r->action] = ($byUser[$uid]['actions'][$r->action] ?? 0) + 1;
        }

        $out = [];
        foreach ($byUser as $u) {
            $parts = [];
            foreach ($u['actions'] as $action => $cnt) {
                $pair = $labels[$action] ?? [$action, $action];
                $parts[] = $cnt . ' ' . ($cnt == 1 ? $pair[0] : $pair[1]);
            }
            $out[] = ['user_id' => $u['user_id'], 'user' => $u['user'], 'total' => $u['total'], 'summary' => implode(' · ', $parts)];
        }
        usort($out, function ($a, $b) { return $b['total'] <=> $a['total']; });

        return [
            'count'       => $rows->count(),
            'users'       => count($out),
            'window_days' => 7,
            'by_user'     => array_slice($out, 0, $limit),
        ];
    }

    //------------- #7 Cash mismatch: recently closed drawers with a variance -------------\\
    private function cashMismatch($limit)
    {
        if (!\Schema::hasTable('cash_registers')) {
            return ['count' => 0, 'window_days' => 7, 'shortage' => 0, 'shifts' => []];
        }

        $since = Carbon::now()->subDays(7)->toDateString();

        $rows = DB::table('cash_registers as cr')
            ->leftJoin('users as u', 'u.id', '=', 'cr.user_id')
            ->where('cr.company_id', Tenant::id())
            ->where('cr.status', 'closed')
            ->whereNull('cr.deleted_at')
            ->whereDate('cr.closed_at', '>=', $since)
            ->whereRaw('ABS(COALESCE(cr.variance,0)) > 0.009')
            ->orderByRaw('ABS(cr.variance) DESC')
            ->get(['cr.id', 'cr.closed_at', 'cr.expected_cash', 'cr.counted_cash', 'cr.variance', 'u.username as cashier']);

        $items = $rows->take($limit)->map(function ($r) {
            return [
                'id'        => $r->id,
                'closed_at' => $r->closed_at,
                'cashier'   => $r->cashier ?: '—',
                'expected'  => round((float) $r->expected_cash, 2),
                'counted'   => round((float) $r->counted_cash, 2),
                'variance'  => round((float) $r->variance, 2),
            ];
        });

        return [
            'count'       => $rows->count(),
            'window_days' => 7,
            'shortage'    => round($rows->where('variance', '<', 0)->sum('variance'), 2),
            'shifts'      => $items->values(),
        ];
    }

    //------------- Yesterday's sale (+ today so far) -------------\\
    private function yesterdaySale()
    {
        $y = Carbon::yesterday()->toDateString();
        $t = Carbon::today()->toDateString();

        $yest = DB::table('sales')->tenant()
            ->where('deleted_at', '=', null)->where('statut', 'completed')
            ->whereDate('date', $y)
            ->selectRaw('COALESCE(SUM(GrandTotal),0) as total, COUNT(*) as bills')->first();

        $todayRow = DB::table('sales')->tenant()
            ->where('deleted_at', '=', null)->where('statut', 'completed')
            ->whereDate('date', $t)
            ->selectRaw('COALESCE(SUM(GrandTotal),0) as total, COUNT(*) as bills')->first();

        return [
            'date'        => $y,
            'total'       => round((float) $yest->total, 2),
            'bills'       => (int) $yest->bills,
            'today_total' => round((float) $todayRow->total, 2),
            'today_bills' => (int) $todayRow->bills,
        ];
    }

    //------------- Top-profit products (window) -------------\\
    // profit per line = (unit sale price − product cost) × qty. Prototype: ignores
    // per-line discounts. Needs products.cost to be set to be meaningful.
    private function topProfit($windowDays, $limit)
    {
        $since = Carbon::now()->subDays($windowDays)->toDateString();

        $rows = DB::table('sale_details as sd')
            ->join('sales as s', 's.id', '=', 'sd.sale_id')
            ->join('products as p', 'p.id', '=', 'sd.product_id')
            ->where('s.company_id', Tenant::id())
            ->where('s.deleted_at', '=', null)
            ->where('s.statut', 'completed')
            ->whereDate('s.date', '>=', $since)
            ->groupBy('sd.product_id')
            ->select('sd.product_id',
                DB::raw('MAX(p.name) as name'),
                DB::raw('MAX(p.code) as code'),
                DB::raw('SUM(sd.quantity) as qty'),
                DB::raw('SUM((sd.price - p.cost) * sd.quantity) as profit'),
                DB::raw('SUM(sd.total) as revenue'))
            ->orderByRaw('SUM((sd.price - p.cost) * sd.quantity) DESC')
            ->limit($limit)
            ->get();

        $items = $rows->map(function ($r) {
            return [
                'id'      => $r->product_id,
                'name'    => $r->name,
                'code'    => $r->code,
                'qty'     => (float) $r->qty,
                'profit'  => round((float) $r->profit, 2),
                'revenue' => round((float) $r->revenue, 2),
            ];
        });

        return [
            'window_days'  => $windowDays,
            'count'        => $items->count(),
            'total_profit' => round($items->sum('profit'), 2),
            'products'     => $items->values(),
        ];
    }

    //------------- Unusual / recent returns (window) -------------\\
    private function unusualReturns($windowDays, $limit)
    {
        $since = Carbon::now()->subDays($windowDays)->toDateString();

        $rows = DB::table('sale_returns as r')
            ->leftJoin('clients as c', 'c.id', '=', 'r.client_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.company_id', Tenant::id())
            ->where('r.deleted_at', '=', null)
            ->whereDate('r.date', '>=', $since)
            ->select('r.id', 'r.Ref', 'r.date', 'r.GrandTotal', 'c.name as client', 'u.username as cashier')
            ->orderBy('r.GrandTotal', 'desc')
            ->get();

        $items = $rows->take($limit)->map(function ($r) {
            return [
                'id'      => $r->id,
                'ref'     => $r->Ref,
                'date'    => $r->date,
                'client'  => $r->client ?: 'Walk-in',
                'cashier' => $r->cashier ?: '—',
                'amount'  => round((float) $r->GrandTotal, 2),
            ];
        });

        return [
            'window_days' => $windowDays,
            'count'       => $rows->count(),
            'total'       => round($rows->sum('GrandTotal'), 2),
            'returns'     => $items->values(),
        ];
    }

    //------------- #1 Reorder today: stock at/below its reorder level -------------\\
    private function reorder($limit)
    {
        $rows = product_warehouse::query()
            ->join('products', 'product_warehouse.product_id', '=', 'products.id')
            ->where('product_warehouse.manage_stock', true)
            ->where('product_warehouse.deleted_at', '=', null)
            ->where('products.deleted_at', '=', null)
            ->where('products.stock_alert', '>', 0)
            ->whereRaw('product_warehouse.qte <= products.stock_alert')
            ->select('products.id', 'products.name', 'products.code', 'product_warehouse.qte', 'products.stock_alert')
            ->orderByRaw('(products.stock_alert - product_warehouse.qte) DESC')
            ->get();

        $items = $rows->map(function ($r) {
            return [
                'id'        => $r->id,
                'name'      => $r->name,
                'code'      => $r->code,
                'qte'       => (float) $r->qte,
                'alert'     => (float) $r->stock_alert,
                // Suggested order = enough to reach ~2× the reorder level (simple heuristic).
                'suggested' => max(1, (int) ceil(($r->stock_alert * 2) - $r->qte)),
                'out'       => ((float) $r->qte) <= 0,
            ];
        });

        return [
            'count'     => $items->count(),
            'out_count' => $items->where('out', true)->count(),
            // Return the full reorder list (capped for safety) so the card can show all of them
            // in a scrollable list — not just the top few.
            'items'     => $items->take(500)->values(),
        ];
    }

    //------------- #4 Customer dues (udhaar): unpaid/partial credit sales -------------\\
    private function dues($limit)
    {
        $rows = DB::table('sales')->tenant()
            ->where('deleted_at', '=', null)
            ->where('statut', 'completed')
            ->whereIn('payment_statut', ['unpaid', 'partial'])
            ->groupBy('client_id')
            ->havingRaw('SUM(GrandTotal) - SUM(paid_amount) > 0.009')
            ->select('client_id',
                DB::raw('SUM(GrandTotal) - SUM(paid_amount) as due'),
                DB::raw('COUNT(*) as pending_count'))
            ->get();

        $clients = Client::whereIn('id', $rows->pluck('client_id')->all())
            ->where('deleted_at', '=', null)
            ->get(['id', 'name', 'phone'])->keyBy('id');

        $items = [];
        $total = 0;
        foreach ($rows as $r) {
            $c = $clients->get($r->client_id);
            if (!$c) continue;   // deleted customer -> skip (matches Customers list)
            $total += $r->due;
            $items[] = [
                'id'            => $r->client_id,
                'name'          => $c->name,
                'phone'         => $c->phone,
                'due'           => round($r->due, 2),
                'pending_count' => (int) $r->pending_count,
            ];
        }
        usort($items, function ($a, $b) { return $b['due'] <=> $a['due']; });

        return [
            'count'     => count($items),
            'total_due' => round($total, 2),
            'customers' => array_slice($items, 0, $limit),
        ];
    }

    //------------- #6 Discount outliers: recent sales over the threshold % -------------\\
    private function discountOutliers($thresholdPct, $windowDays, $limit)
    {
        $since = Carbon::now()->subDays($windowDays)->toDateString();

        // A sale's real discount is the sum of its LINE-ITEM discounts (POS "Quick Sale"
        // discounts are applied per line, not order-level) PLUS any order-level discount.
        // The old version only looked at sales.discount / sales.discount_percentage, so a
        // sale discounted entirely at the line level (e.g. RS 200/unit) showed 0% and was
        // missed. We now aggregate the detail rows:
        //   gross     = pre-discount merchandise value = SUM(price * qty)
        //   line_disc = SUM(per-unit discount * qty); method '1' = %, else fixed amount
        //   order_pct is applied to the post-line subtotal (matches create_pos_sale).
        // DB::table (not Sale::query) → scope by hand: company + non-deleted.
        $rows = DB::table('sales')
            ->leftJoin('sale_details', 'sale_details.sale_id', '=', 'sales.id')
            ->leftJoin('clients', 'clients.id', '=', 'sales.client_id')
            ->leftJoin('users', 'users.id', '=', 'sales.user_id')
            ->where('sales.company_id', Tenant::id())
            ->whereNull('sales.deleted_at')
            ->where('sales.statut', 'completed')
            ->whereDate('sales.date', '>=', $since)
            ->groupBy('sales.id', 'sales.Ref', 'sales.date', 'sales.GrandTotal',
                'sales.discount', 'sales.discount_percentage', 'clients.name', 'users.username')
            ->select('sales.id', 'sales.Ref', 'sales.date', 'sales.GrandTotal',
                'sales.discount', 'sales.discount_percentage',
                'clients.name as client', 'users.username as cashier',
                DB::raw('COALESCE(SUM(sale_details.price * sale_details.quantity), 0) as gross'),
                DB::raw("COALESCE(SUM(CASE WHEN sale_details.discount_method = '1' "
                    . "THEN sale_details.price * sale_details.discount / 100 * sale_details.quantity "
                    . "ELSE sale_details.discount * sale_details.quantity END), 0) as line_disc"))
            ->get();

        $items = $rows->map(function ($r) {
            $grand    = (float) $r->GrandTotal;
            $gross    = (float) $r->gross;
            $lineDisc = (float) $r->line_disc;
            $orderFlat = (float) $r->discount;
            $orderPct  = (float) $r->discount_percentage;
            // Order-level % applies after the line discounts (same order as the sale screen).
            $orderPctAmt = max(0, $gross - $lineDisc) * $orderPct / 100;
            $totalDisc   = $lineDisc + $orderFlat + $orderPctAmt;
            // Effective discount = total discount as a share of the pre-discount value.
            $eff = $gross > 0 ? ($totalDisc / $gross) * 100 : 0;
            return [
                'id'       => $r->id,
                'ref'      => $r->Ref,
                'date'     => $r->date,
                'client'   => $r->client ?: 'Walk-in',
                'cashier'  => $r->cashier ?: '—',
                'grand'    => round($grand, 2),
                'discount' => round($totalDisc, 2),
                'pct'      => round($eff, 1),
            ];
        })
        ->filter(function ($x) use ($thresholdPct) { return $x['pct'] >= $thresholdPct; })
        ->sortByDesc('pct')
        ->values();

        return [
            'count'         => $items->count(),
            'threshold_pct' => $thresholdPct,
            'window_days'   => $windowDays,
            'sales'         => $items->take($limit)->values(),
        ];
    }

    //------------- #3 Slow-movers / dead stock: on-hand, not sold in N days -------------\\
    private function slowMovers($days, $limit)
    {
        $cutoff = Carbon::now()->subDays($days)->toDateString();

        $stock = product_warehouse::query()
            ->join('products', 'product_warehouse.product_id', '=', 'products.id')
            ->where('product_warehouse.manage_stock', true)
            ->where('product_warehouse.deleted_at', '=', null)
            ->where('products.deleted_at', '=', null)
            ->groupBy('product_warehouse.product_id')
            ->havingRaw('SUM(product_warehouse.qte) > 0')
            ->select('product_warehouse.product_id',
                DB::raw('SUM(product_warehouse.qte) as qte'),
                DB::raw('MAX(products.name) as name'),
                DB::raw('MAX(products.code) as code'),
                DB::raw('MAX(products.cost) as cost'))
            ->get();

        if ($stock->isEmpty()) {
            return ['count' => 0, 'days' => $days, 'value' => 0, 'products' => []];
        }

        // Last sold date per product, from non-deleted sales only.
        $lastSold = DB::table('sale_details as sd')
            ->join('sales as s', 's.id', '=', 'sd.sale_id')
            ->where('s.company_id', Tenant::id())
            ->where('s.deleted_at', '=', null)
            ->whereIn('sd.product_id', $stock->pluck('product_id')->all())
            ->select('sd.product_id', DB::raw('MAX(sd.date) as last_sold'))
            ->groupBy('sd.product_id')
            ->get()->keyBy('product_id');

        $items = [];
        $value = 0;
        foreach ($stock as $s) {
            $ls = optional($lastSold->get($s->product_id))->last_sold;
            if ($ls !== null && $ls >= $cutoff) {
                continue;   // sold within the window -> not slow
            }
            $stockValue = round(((float) $s->qte) * ((float) $s->cost), 2);
            $value += $stockValue;
            $items[] = [
                'id'          => $s->product_id,
                'name'        => $s->name,
                'code'        => $s->code,
                'qte'         => (float) $s->qte,
                'last_sold'   => $ls,   // null = never sold
                'stock_value' => $stockValue,
            ];
        }
        usort($items, function ($a, $b) { return $b['stock_value'] <=> $a['stock_value']; });

        return [
            'count'    => count($items),
            'days'     => $days,
            'value'    => round($value, 2),
            'products' => array_slice($items, 0, $limit),
        ];
    }
}
