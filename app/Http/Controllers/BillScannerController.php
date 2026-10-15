<?php

namespace App\Http\Controllers;

use App\Support\BillExtractor;
use Illuminate\Http\Request;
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

        return response()->json([
            'success'  => true,
            'currency' => trim((string) ($data['currency'] ?? '')),
            'items'    => $items,
            'totals'   => [
                'subtotal'       => $this->num($data['subtotal'] ?? 0),
                'discount_total' => $this->num($data['discount_total'] ?? 0),
                'grand_total'    => $this->num($data['grand_total'] ?? 0),
            ],
        ]);
    }

    private function num($v): float
    {
        if (is_string($v)) {
            $v = preg_replace('/[^0-9.\-]/', '', $v);
        }
        return round((float) $v, 4);
    }
}
