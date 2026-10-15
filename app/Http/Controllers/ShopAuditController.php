<?php

namespace App\Http\Controllers;

use App\Models\ShopAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

/**
 * Shop Audit — a saved periodic health check for the shop. It gathers (from existing data) the
 * cash gap, customer dues, supplier payables, unusual discounts, low/slow stock and staff activity,
 * scores it, and stores one row per audit so the shop can file them and compare over time.
 * Everything is tenant-scoped (->tenant() on raw queries, BelongsToCompany on the model).
 */
class ShopAuditController extends Controller
{
    //--------- Gather the current metrics (used to pre-fill a new audit, and recomputed on save) ---\\
    private function gather(Request $request): array
    {
        $companyId = optional($request->user('api'))->company_id;

        $periodDays = (int) $request->get('period_days', 30);
        if ($periodDays <= 0) $periodDays = 30;
        $slowDays = (int) $request->get('slow_days', $periodDays);
        if ($slowDays <= 0) $slowDays = 30;
        $discThreshold = (float) $request->get('discount_threshold', 20);   // percent
        if ($discThreshold <= 0) $discThreshold = 20;

        $since      = Carbon::now()->subDays($periodDays)->toDateString();
        $slowCutoff = Carbon::now()->subDays($slowDays)->toDateString();

        // --- Money owed TO us (customer udhaar) ---
        $customerDues = (float) DB::table('sales')->tenant()
            ->whereNull('deleted_at')->where('statut', 'completed')
            ->whereIn('payment_statut', ['unpaid', 'partial'])
            ->selectRaw('COALESCE(SUM(GrandTotal - paid_amount), 0) as d')->value('d');

        // --- Money WE owe (supplier payables) ---
        $supplierPayables = (float) DB::table('purchases')->tenant()
            ->whereNull('deleted_at')->where('statut', 'received')
            ->whereIn('payment_statut', ['unpaid', 'partial'])
            ->selectRaw('COALESCE(SUM(GrandTotal - paid_amount), 0) as d')->value('d');

        // --- Unusual (big) discounts in the period ---
        $discWhere = '(COALESCE(discount_percentage,0) >= ? OR (discount > 0 AND (discount / NULLIF(GrandTotal + discount,0)) * 100 >= ?))';
        $bd = DB::table('sales')->tenant()
            ->whereNull('deleted_at')->where('statut', 'completed')
            ->whereDate('date', '>=', $since)
            ->whereRaw($discWhere, [$discThreshold, $discThreshold])
            ->selectRaw('COUNT(*) as c, COALESCE(SUM(discount),0) as t')->first();
        $bigDiscountCount = (int) ($bd->c ?? 0);
        $bigDiscountTotal = (float) ($bd->t ?? 0);
        $bigDiscounts = DB::table('sales')->tenant()
            ->whereNull('deleted_at')->where('statut', 'completed')
            ->whereDate('date', '>=', $since)
            ->whereRaw($discWhere, [$discThreshold, $discThreshold])
            ->orderByDesc('date')->limit(50)
            ->get(['id', 'Ref', 'date', 'GrandTotal', 'discount', 'discount_percentage']);

        // --- Low stock (at/below the reorder alert) ---
        $lowStock = DB::table('product_warehouse as pw')
            ->join('products as p', 'p.id', '=', 'pw.product_id')
            ->when($companyId, fn($q) => $q->where('p.company_id', $companyId))
            ->whereNull('p.deleted_at')->whereNull('pw.deleted_at')
            ->where('pw.manage_stock', true)
            ->where('p.stock_alert', '>', 0)
            ->whereRaw('pw.qte <= p.stock_alert')
            ->orderBy('pw.qte')
            ->limit(100)
            ->get(['p.id', 'p.name', 'p.code', 'pw.qte', 'p.stock_alert']);
        $lowStockCount = $lowStock->count();

        // --- Slow / dead stock (has stock but no sale since the cutoff) ---
        $recentlySold = DB::table('sale_details as sd')
            ->join('sales as s', 's.id', '=', 'sd.sale_id')
            ->when($companyId, fn($q) => $q->where('s.company_id', $companyId))
            ->whereNull('s.deleted_at')
            ->whereDate('s.date', '>=', $slowCutoff)
            ->distinct()->pluck('sd.product_id')->all();
        $slowStock = DB::table('product_warehouse as pw')
            ->join('products as p', 'p.id', '=', 'pw.product_id')
            ->when($companyId, fn($q) => $q->where('p.company_id', $companyId))
            ->whereNull('p.deleted_at')->whereNull('pw.deleted_at')
            ->where('pw.manage_stock', true)
            ->where('pw.qte', '>', 0)
            ->when(count($recentlySold), fn($q) => $q->whereNotIn('pw.product_id', $recentlySold))
            ->orderByDesc('pw.qte')
            ->limit(100)
            ->get(['p.id', 'p.name', 'p.code', 'pw.qte']);
        $slowStockCount = $slowStock->count();

        // --- Latest cash shift (reference for the cash count) ---
        $cash = DB::table('cash_registers')->tenant()
            ->whereNull('deleted_at')
            ->orderByDesc('id')->first();
        $expectedCash = null;
        if ($cash) {
            $expectedCash = $cash->expected_cash !== null
                ? (float) $cash->expected_cash
                : (float) (($cash->opening_cash ?? 0) + ($cash->cash_sales ?? 0));
        }

        // --- Staff activity in the period ---
        $staffActions = (int) DB::table('activity_logs')->tenant()
            ->whereDate('created_at', '>=', $since)->count();
        $sensitiveActions = (int) DB::table('activity_logs')->tenant()
            ->whereDate('created_at', '>=', $since)->where('sensitive', 1)->count();

        // --- Period sales (context) ---
        $salesTotal = (float) DB::table('sales')->tenant()
            ->whereNull('deleted_at')->where('statut', 'completed')
            ->whereDate('date', '>=', $since)
            ->selectRaw('COALESCE(SUM(GrandTotal),0) as t')->value('t');

        return [
            'period_days'        => $periodDays,
            'slow_days'          => $slowDays,
            'discount_threshold' => $discThreshold,
            'customer_dues'      => $customerDues,
            'supplier_payables'  => $supplierPayables,
            'big_discount_count' => $bigDiscountCount,
            'big_discount_total' => $bigDiscountTotal,
            'low_stock_count'    => $lowStockCount,
            'slow_stock_count'   => $slowStockCount,
            'expected_cash'      => $expectedCash,
            'staff_actions_count' => $staffActions,
            'sensitive_actions'  => $sensitiveActions,
            'sales_total'        => $salesTotal,
            // detail lists (stored in the audit snapshot)
            'lists' => [
                'big_discounts' => $bigDiscounts,
                'low_stock'     => $lowStock,
                'slow_stock'    => $slowStock,
            ],
        ];
    }

    // Score the audit 0-100 from the gathered figures + the counted cash.
    private function scoreOf(array $g, $countedCash): array
    {
        $score = 100;
        $flags = [];
        $cashDiff = null;
        if ($countedCash !== null && $g['expected_cash'] !== null) {
            $cashDiff = round(((float) $countedCash) - ((float) $g['expected_cash']), 2);
            if (abs($cashDiff) >= 1) { $score -= 15; $flags[] = 'cash_mismatch'; }
        }
        if ($g['big_discount_count'] > 0) { $score -= 10; $flags[] = 'big_discounts'; }
        if ($g['slow_stock_count'] > 0)   { $score -= 10; $flags[] = 'slow_stock'; }
        if ($g['low_stock_count'] > 0)    { $score -= 10; $flags[] = 'low_stock'; }
        if ($g['customer_dues'] > 0)      { $score -= 10; $flags[] = 'customer_dues'; }
        if ($g['supplier_payables'] > 0)  { $score -= 5;  $flags[] = 'supplier_payables'; }
        if ($g['sensitive_actions'] > 0)  { $score -= 10; $flags[] = 'sensitive_activity'; }
        $score = max(0, $score);
        return [
            'score'    => $score,
            'status'   => $score >= 80 ? 'ok' : 'attention',
            'flags'    => $flags,
            'cash_diff' => $cashDiff,
        ];
    }

    //--------------- Pre-fill a new audit (GET shop_audit/prepare) ---------------\\
    public function prepare(Request $request)
    {
        $g = $this->gather($request);
        return response()->json(['metrics' => $g], 200);
    }

    //--------------- Save an audit (POST shop_audit) ---------------\\
    public function store(Request $request)
    {
        $g = $this->gather($request);   // recompute server-side (don't trust client figures)

        $countedCash = $request->filled('counted_cash') ? (float) $request->counted_cash : null;
        $s = $this->scoreOf($g, $countedCash);

        $ref = 'SA_' . str_pad((string) (ShopAudit::count() + 1), 4, '0', STR_PAD_LEFT);

        $audit = ShopAudit::create([
            'user_id'            => optional($request->user('api'))->id,
            'ref'                => $ref,
            'audit_date'         => Carbon::now()->toDateString(),
            'period_days'        => $g['period_days'],
            'counted_cash'       => $countedCash,
            'expected_cash'      => $g['expected_cash'],
            'cash_diff'          => $s['cash_diff'],
            'customer_dues'      => $g['customer_dues'],
            'supplier_payables'  => $g['supplier_payables'],
            'discount_threshold' => $g['discount_threshold'],
            'big_discount_count' => $g['big_discount_count'],
            'big_discount_total' => $g['big_discount_total'],
            'slow_days'          => $g['slow_days'],
            'slow_stock_count'   => $g['slow_stock_count'],
            'low_stock_count'    => $g['low_stock_count'],
            'staff_actions_count' => $g['staff_actions_count'],
            'score'              => $s['score'],
            'status'             => $s['status'],
            'notes'              => $request->get('notes'),
            'data'               => [
                'metrics' => array_except_lists($g),
                'flags'   => $s['flags'],
                'lists'   => $g['lists'],
            ],
        ]);

        return response()->json(['success' => true, 'id' => $audit->id, 'ref' => $ref, 'score' => $s['score'], 'status' => $s['status']], 200);
    }

    //--------------- List saved audits (GET shop_audit) ---------------\\
    public function index(Request $request)
    {
        $audits = ShopAudit::whereNull('deleted_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get([
                'id', 'ref', 'audit_date', 'user_id', 'score', 'status', 'period_days',
                'counted_cash', 'expected_cash', 'cash_diff', 'customer_dues', 'supplier_payables',
                'big_discount_count', 'low_stock_count', 'slow_stock_count', 'staff_actions_count',
            ]);

        // Attach the auditor's name without an N+1.
        $userNames = DB::table('users')->whereIn('id', $audits->pluck('user_id')->filter()->unique()->all())
            ->pluck('username', 'id');
        $data = $audits->map(function ($a) use ($userNames) {
            $arr = (array) $a->getAttributes();
            $arr['by'] = $userNames[$a->user_id] ?? '—';
            return $arr;
        });

        return response()->json(['audits' => $data], 200);
    }

    //--------------- View one saved audit (GET shop_audit/{id}) ---------------\\
    public function show(Request $request, $id)
    {
        $audit = ShopAudit::whereNull('deleted_at')->findOrFail($id);
        $by = DB::table('users')->where('id', $audit->user_id)->value('username');
        $out = $audit->toArray();
        $out['by'] = $by ?: '—';
        return response()->json(['audit' => $out], 200);
    }

    //--------------- Delete a saved audit (DELETE shop_audit/{id}) ---------------\\
    public function destroy(Request $request, $id)
    {
        $audit = ShopAudit::whereNull('deleted_at')->findOrFail($id);
        $audit->deleted_at = Carbon::now();
        $audit->save();
        return response()->json(['success' => true], 200);
    }
}

if (!function_exists('array_except_lists')) {
    // Strip the heavy detail lists from the metrics before storing them twice.
    function array_except_lists(array $g): array
    {
        unset($g['lists']);
        return $g;
    }
}
