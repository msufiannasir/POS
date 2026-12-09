<?php

namespace App\Http\Controllers;

use App\Models\BillAttachment;
use App\Support\BillExtractor;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManagerStatic as Image;

/**
 * AI Previous-Bill Scanner (backend).
 *
 * The cashier photographs an OLD bill/receipt; this endpoint reads it with the
 * super-admin's chosen AI provider (Claude / OpenAI / Gemini — see App\Support\BillExtractor)
 * and returns the bill's line items as structured JSON:
 *
 *   { currency, items:[{name, qty, unit_price, discount, line_total}],
 *     subtotal, discount_total, grand_total }
 *
 * It is READ-ONLY — nothing is written to the database here. The frontend matches the
 * returned items to the shop's inventory, the cashier reviews them, and only then are
 * rows added to a sale/purchase through the normal save path.
 *
 * Cloud-only: needs internet + a configured provider key. On offline/desktop installs the
 * feature is hidden by the frontend. Gated per shop by the 'bill_scanner' feature flag.
 */
class BillScannerController extends BaseController
{
    private const MAX_EDGE = 1600;   // downscale long edge before sending (legible + cheaper)

    public function extract(Request $request)
    {
        $request->validate([
            'image' => 'required|image|max:12288',   // 12 MB raw phone photo
        ]);

        $img = $request->file('image');
        if (!$img || !$img->isValid()) {
            return response()->json(['success' => false, 'message' => 'Invalid image upload.'], 422);
        }

        // Downscale + re-encode to JPEG so the payload and token cost stay reasonable.
        try {
            $jpeg = (string) Image::make($img->getRealPath())
                ->resize(self::MAX_EDGE, self::MAX_EDGE, function ($c) {
                    $c->aspectRatio();
                    $c->upsize();
                })
                ->encode('jpg', 85);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Could not read the image file.'], 422);
        }

        // Read the bill with the active provider (handles key-missing / errors / refusals).
        $result = BillExtractor::run(base64_encode($jpeg));
        if ($result['status'] !== 200) {
            return response()->json(['success' => false, 'message' => $result['message']], $result['status']);
        }

        $data = $result['data'];

        // Normalise each row to safe numbers the frontend can trust.
        $items = [];
        foreach (($data['items'] ?? []) as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $items[] = [
                'name'       => $name,
                'qty'        => $this->num($row['qty'] ?? 0),
                'unit_price' => $this->num($row['unit_price'] ?? 0),
                'discount'   => $this->num($row['discount'] ?? 0),
                'line_total' => $this->num($row['line_total'] ?? 0),
            ];
        }

        // Record-keeping: keep the scanned bill as a PENDING payment-proof attachment; the till links
        // it to the sale when created, so it shows in that sale's Payment Proof. Best-effort — a
        // storage failure must never break the scan/extract the cashier is doing.
        $scanId = \App\Models\CreditAttachment::storePendingBill($jpeg, Tenant::id(), optional($request->user('api'))->id);

        return response()->json([
            'success'  => true,
            'currency' => trim((string) ($data['currency'] ?? '')),
            'items'    => $items,
            'scan_id'  => $scanId,   // pass back so the host can link the bill to the saved record
            'totals'   => [
                'subtotal'       => $this->num($data['subtotal'] ?? 0),
                'discount_total' => $this->num($data['discount_total'] ?? 0),
                'grand_total'    => $this->num($data['grand_total'] ?? 0),
            ],
        ]);
    }

    /** Save the original upload privately + a pending bill_attachments row. Returns its id (or null). */
    private function storePendingBill(Request $request, $uploaded): ?int
    {
        if (!$uploaded) {
            return null;
        }
        try {
            $cid  = Tenant::id();
            $ext  = strtolower($uploaded->getClientOriginalExtension() ?: 'jpg');
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'], true)) {
                $ext = 'jpg';
            }
            $name = 'bill_' . ($cid ?: 'x') . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            // Store the ORIGINAL file (not the downscaled AI copy) under storage/app/bill_scans/.
            Storage::disk('local')->putFileAs('bill_scans', $uploaded, $name);

            $att = new BillAttachment;
            $att->company_id    = $cid;
            $att->record_type   = 'pending';
            $att->record_id     = null;
            $att->file_path     = 'bill_scans/' . $name;
            $att->original_name = $uploaded->getClientOriginalName();
            $att->mime          = $uploaded->getClientMimeType() ?: 'image/jpeg';
            $att->size          = $uploaded->getSize();
            $att->user_id       = optional($request->user('api'))->id;
            $att->save();

            $this->purgeOrphanBills();
            return $att->id;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Link a pending scanned bill to the record it became (sale/purchase/quotation/sale_return).
     * Called by the host right after it creates the record. Company-scoped by the model.
     */
    public function link(Request $request)
    {
        $request->validate([
            'scan_id' => 'required|integer',
            'type'    => 'required|string',
            'id'      => 'required|integer',
        ]);
        $type = $request->input('type');
        if (!in_array($type, ['sale', 'purchase', 'quotation', 'sale_return'], true)) {
            return response()->json(['success' => false, 'message' => 'Unknown record type.'], 422);
        }
        Tenant::ensureBoundFromWarehouse($request->input('warehouse_id'));
        $att = BillAttachment::find($request->input('scan_id'));   // BelongsToCompany scopes this
        if (!$att) {
            return response()->json(['success' => false, 'message' => 'Bill not found.'], 404);
        }
        // Only a still-pending row is linked (idempotent: a re-link is a harmless no-op).
        if ($att->record_type === 'pending') {
            $att->record_type = $type;
            $att->record_id   = (int) $request->input('id');
            $att->save();
        }
        return response()->json(['success' => true, 'id' => $att->id]);
    }

    /** List the bill(s) kept for a record, for the "View original bill" button on its detail page. */
    public function forRecord(Request $request, $type, $id)
    {
        $atts = BillAttachment::where('record_type', $type)->where('record_id', (int) $id)
            ->orderBy('id')->get();
        return response()->json([
            'success'     => true,
            'attachments' => $atts->map(fn($a) => [
                'id'            => $a->id,
                'path'          => 'bill_scanner/file/' . $a->id,  // fetch via axios (carries auth)
                'original_name' => $a->original_name,
                'mime'          => $a->mime,
                'scanned_at'    => optional($a->created_at)->toDateTimeString(),
            ])->values(),
        ]);
    }

    /** Stream a kept bill file. Auth (api guard) + company scope (model) = authorized users only. */
    public function file(Request $request, $id)
    {
        $att = BillAttachment::find($id);   // BelongsToCompany scopes to this shop
        if (!$att || !Storage::disk('local')->exists($att->file_path)) {
            abort(404);
        }
        return response()->file(
            Storage::disk('local')->path($att->file_path),
            ['Content-Type' => $att->mime ?: 'application/octet-stream']
        );
    }

    /** Delete abandoned pending bills (scanned but never attached to a record) older than 12h. */
    private function purgeOrphanBills(): void
    {
        try {
            $old = BillAttachment::where('record_type', 'pending')
                ->where('created_at', '<', now()->subHours(12))->get();
            foreach ($old as $o) {
                try { Storage::disk('local')->delete($o->file_path); } catch (\Throwable $e) {}
                $o->delete();
            }
        } catch (\Throwable $e) {}
    }

    private function num($v): float
    {
        if (is_string($v)) {
            $v = preg_replace('/[^0-9.\-]/', '', $v);
        }
        return round((float) $v, 4);
    }
}
