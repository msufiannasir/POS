<?php

namespace App\Http\Controllers;

use App\Models\CashRegister;
use App\Support\Tenant;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CashRegisterController extends BaseController
{
    //------------- Current open shift for the logged-in user (+ live expected) -------------\\
    public function current(Request $request)
    {
        $shift = CashRegister::where('status', 'open')
            ->where('user_id', Auth::id())
            ->orderBy('id', 'desc')
            ->first();

        if (!$shift) {
            return response()->json(['success' => true, 'open' => false, 'shift' => null]);
        }

        $cashSales = $this->cashSalesSince($shift->opened_at);
        $expected  = round($shift->opening_cash + $cashSales, 2);

        return response()->json([
            'success'  => true,
            'open'     => true,
            'shift'    => [
                'id'            => $shift->id,
                'opened_at'     => (string) $shift->opened_at,
                'opening_cash'  => (float) $shift->opening_cash,
                'cash_sales'    => round($cashSales, 2),
                'expected_cash' => $expected,
            ],
        ]);
    }

    //------------- Open a shift -------------\\
    public function open(Request $request)
    {
        $request->validate(['opening_cash' => 'required|numeric|min:0']);

        $already = CashRegister::where('status', 'open')->where('user_id', Auth::id())->exists();
        if ($already) {
            return response()->json(['success' => false, 'message' => 'A cash drawer is already open. Close it first.'], 422);
        }

        $shift = CashRegister::create([
            'user_id'      => Auth::id(),
            'warehouse_id' => $request->warehouse_id,
            'status'       => 'open',
            'opened_at'    => Carbon::now(),
            'opening_cash' => (float) $request->opening_cash,
        ]);

        return response()->json(['success' => true, 'id' => $shift->id]);
    }

    //------------- Close a shift: expected vs counted -> variance -------------\\
    public function close(Request $request)
    {
        $request->validate(['counted_cash' => 'required|numeric|min:0']);

        $shift = CashRegister::where('status', 'open')->where('user_id', Auth::id())->orderBy('id', 'desc')->first();
        if (!$shift) {
            return response()->json(['success' => false, 'message' => 'No open cash drawer to close.'], 422);
        }

        $cashSales = $this->cashSalesSince($shift->opened_at);
        $expected  = round($shift->opening_cash + $cashSales, 2);
        $counted   = round((float) $request->counted_cash, 2);
        $variance  = round($counted - $expected, 2);

        $shift->update([
            'status'        => 'closed',
            'closed_at'     => Carbon::now(),
            'cash_sales'    => round($cashSales, 2),
            'expected_cash' => $expected,
            'counted_cash'  => $counted,
            'variance'      => $variance,
            'note'          => $request->note,
        ]);

        return response()->json([
            'success'       => true,
            'expected_cash' => $expected,
            'counted_cash'  => $counted,
            'variance'      => $variance,
        ]);
    }

    //------------- Recent shift history -------------\\
    public function index(Request $request)
    {
        $rows = CashRegister::where('status', 'closed')
            ->leftJoin('users', 'users.id', '=', 'cash_registers.user_id')
            ->orderBy('cash_registers.closed_at', 'desc')
            ->limit(20)
            ->get([
                'cash_registers.id', 'cash_registers.opened_at', 'cash_registers.closed_at',
                'cash_registers.opening_cash', 'cash_registers.cash_sales', 'cash_registers.expected_cash',
                'cash_registers.counted_cash', 'cash_registers.variance', 'cash_registers.note',
                'users.username as cashier',
            ]);

        return response()->json(['success' => true, 'shifts' => $rows]);
    }

    //------------- Cash collected (cash sale payments) since a timestamp -------------\\
    private function cashSalesSince($since)
    {
        return (float) DB::table('payment_sales')
            ->where('company_id', Tenant::id())
            ->whereNull('deleted_at')
            ->where('Reglement', 'cash')
            ->where('created_at', '>=', $since)
            ->sum('montant');
    }
}
