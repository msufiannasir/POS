<?php

namespace App\Http\Controllers;

use App\Models\MobileSaleRequest;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Cashier-facing side of Mobile Sale approval. A paired phone's "Sell here" checkout lands here as a
 * PENDING request (MobilePosController@checkout, when the mobile_sale_approval feature is on). The
 * cashier lists them in the "Mobile Sale" tab and approves/rejects. Approve replays the request
 * through the normal POS sale pipeline (so stock + payment behave exactly like a till sale).
 *
 * All endpoints are company-scoped (Tenant::companyIdForWrite) and gated by the mobile_sale_approval
 * feature via EnsureFeatureEnabled (config/features.php paths: 'mobile-sales').
 */
class MobileSaleController extends Controller
{
    private function companyId(): int
    {
        return (int) Tenant::companyIdForWrite(null);
    }

    /** GET mobile-sales?status=pending — list requests for the Mobile Sale tab. */
    public function index(Request $request)
    {
        $company = $this->companyId();
        if (!$company) return response()->json(['requests' => []]);

        $status = (string) $request->query('status', 'pending');
        $q = MobileSaleRequest::where('company_id', $company)->orderByDesc('id');
        if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $q->where('status', $status);
        }
        $rows = $q->limit(200)->get();

        $out = $rows->map(function ($r) {
            $items = json_decode($r->items, true) ?: [];
            return [
                'id'           => $r->id,
                'device_label' => $r->device_label ?: 'Phone',
                'items'        => $items,
                'item_count'   => count($items),
                'qty_total'    => array_sum(array_map(fn ($i) => (float) ($i['qty'] ?? 0), $items)),
                'grand_total'  => (float) $r->grand_total,
                'discount'     => (float) $r->discount,
                'payment'      => $r->payment_method,
                'status'       => $r->status,
                'sale_id'      => $r->sale_id,
                'reject_reason'=> $r->reject_reason,
                // Payment-proof photo the phone attached (image file in public/images/credit_proofs/).
                'proof_url'    => $r->proof_path ? url('images/credit_proofs/' . $r->proof_path) : null,
                'created_at'   => optional($r->created_at)->toDateTimeString(),
            ];
        })->all();

        return response()->json(['requests' => $out]);
    }

    /** GET mobile-sales/pending-count — badge counter for the till. */
    public function pendingCount()
    {
        $company = $this->companyId();
        $n = $company ? MobileSaleRequest::where('company_id', $company)->where('status', 'pending')->count() : 0;
        return response()->json(['count' => $n]);
    }

    /** PUT mobile-sales/{id} — cashier edits a PENDING request (qty, remove items, discount, payment)
     *  before approving. Prices stay catalog-controlled (re-quoted); only qty/items/discount/payment change. */
    public function update(Request $request, $id)
    {
        $company = $this->companyId();
        $req = MobileSaleRequest::where('company_id', $company)->where('id', (int) $id)->where('status', 'pending')->first();
        if (!$req) return response()->json(['ok' => false, 'message' => 'Request not found or already handled.'], 404);

        $items = (array) $request->input('items', []);
        $itemsRaw = [];
        foreach ($items as $i) {
            $code = trim((string) ($i['code'] ?? ''));
            $qty  = (float) ($i['qty'] ?? 0);
            if ($code !== '' && $qty > 0) $itemsRaw[] = ['code' => $code, 'qty' => $qty];
        }
        if (!$itemsRaw) return response()->json(['ok' => false, 'message' => 'Keep at least one item.'], 422);

        $q = app(MobilePosController::class)->quote($request, $itemsRaw);
        if (!empty($q['unknown'])) return response()->json(['ok' => false, 'message' => 'Unknown code(s): ' . implode(', ', $q['unknown'])], 422);
        if (empty($q['items'])) return response()->json(['ok' => false, 'message' => 'Nothing to sell.'], 422);

        $grand    = (float) $q['grand'];
        $discount = round(max(0.0, (float) $request->input('discount', 0)), 2);
        if ($discount > $grand) $discount = $grand;

        $req->update([
            'items'          => json_encode($q['items']),
            'discount'       => $discount,
            'payment_method' => (string) ($request->input('payment_method') ?: $req->payment_method),
            'grand_total'    => round($grand - $discount, 2),
        ]);
        return response()->json(['ok' => true]);
    }

    /** POST mobile-sales/{id}/approve — create the real sale via the POS pipeline, then mark approved. */
    public function approve(Request $request, $id)
    {
        $company = $this->companyId();
        $req = MobileSaleRequest::where('company_id', $company)->where('id', (int) $id)->first();
        if (!$req) return response()->json(['ok' => false, 'message' => 'Request not found.'], 404);
        if ($req->status !== 'pending') {
            return response()->json(['ok' => false, 'message' => 'This request was already ' . $req->status . '.'], 409);
        }

        // Claim it atomically so two cashiers can't both approve the same one.
        $claimed = MobileSaleRequest::where('id', $req->id)->where('status', 'pending')->update(['status' => 'processing']);
        if (!$claimed) return response()->json(['ok' => false, 'message' => 'Already being handled.'], 409);

        $items = json_decode($req->items, true) ?: [];
        $itemsRaw = array_map(fn ($i) => ['code' => $i['code'] ?? '', 'qty' => $i['qty'] ?? 1], $items);

        $resp = app(MobilePosController::class)->placePosSale(
            $request, $itemsRaw, $req->warehouse_id, $req->client_id, $req->payment_method, (float) $req->discount
        );
        $body = method_exists($resp, 'getData') ? $resp->getData(true) : [];

        if (empty($body['ok'])) {
            // Sale failed (e.g. out of stock now) — put it back to pending and surface the reason.
            MobileSaleRequest::where('id', $req->id)->update(['status' => 'pending']);
            return $resp;
        }

        MobileSaleRequest::where('id', $req->id)->update([
            'status'      => 'approved',
            'sale_id'     => $body['id'],
            'approved_by' => optional(Auth::user())->id,
            'approved_at' => now(),
        ]);

        // Carry the phone's optional payment-proof photo onto the real sale.
        if ($req->proof_path) {
            app(MobilePosController::class)->attachProofToSale((int) $body['id'], $req->proof_path, optional(Auth::user())->id);
        }

        // Log the completed mobile "Sell here" sale so the Alerts channel breakdown counts it
        // (the direct path logs 'sale' too; this covers the approval path).
        \App\Models\MobileActivity::record(
            $company,
            $req->device_id ? \App\Models\MobileDevice::find($req->device_id) : null,
            'sale', 'Sale (approved)', $body['invoice_ref'] ?? ('#' . $body['id']), (float) $req->grand_total
        );

        return response()->json(['ok' => true, 'sale_id' => $body['id'], 'ref' => $body['invoice_ref'] ?? null]);
    }

    /** POST mobile-sales/{id}/reject — discard the request (nothing was sold). */
    public function reject(Request $request, $id)
    {
        $company = $this->companyId();
        $req = MobileSaleRequest::where('company_id', $company)->where('id', (int) $id)->whereIn('status', ['pending', 'processing'])->first();
        if (!$req) return response()->json(['ok' => false, 'message' => 'Request not found or already handled.'], 404);

        $req->update([
            'status'        => 'rejected',
            'reject_reason' => mb_substr((string) $request->input('reason', ''), 0, 240) ?: null,
            'approved_by'   => optional(Auth::user())->id,
            'approved_at'   => now(),
        ]);
        return response()->json(['ok' => true]);
    }
}
