<?php

namespace App\Support;

use App\Models\Sale;
use App\Models\Purchase;
use App\Models\PaymentSale;
use App\Models\PaymentPurchase;
use App\Models\Client;
use App\Models\Provider;
use App\Models\Company;
use App\Models\CreditAttachment;
use DB;
use PDF;

/**
 * Builds the credit invoice PDF (showing CURRENT Total / Paid / Remaining) and stores it as a
 * proof attachment. Shared by CreditController (manual "Generate invoice" + checkout) and the
 * Pay-due flow (so the invoice refreshes whenever more is paid, instead of going stale).
 */
class CreditInvoice
{
    const PROOF_DIR    = '/images/credit_proofs';
    const AUTO_NOTE    = 'Auto-generated invoice';
    const RECEIPT_NOTE = 'Auto-generated receipt';

    /**
     * Build + save the invoice, REPLACING any previous auto invoice for this sale/purchase so
     * there is always exactly one, up-to-date invoice. Returns the attachment array, or null.
     */
    public static function generate(string $type, int $refId, $userId = null): ?array
    {
        if ($type === 'sale') {
            $row = Sale::whereNull('deleted_at')->where('id', $refId)
                ->first(['id', 'Ref', 'date', 'client_id', 'company_id', 'GrandTotal', 'paid_amount']);
            if (!$row) {
                return null;
            }
            $party = Client::where('id', $row->client_id)->first(['name', 'phone']);
            $items = DB::table('sale_details')
                ->leftJoin('products', 'products.id', '=', 'sale_details.product_id')
                ->where('sale_details.sale_id', $refId)
                ->get(['products.name as name', 'sale_details.quantity', 'sale_details.price', 'sale_details.total']);
        } else {
            $row = Purchase::whereNull('deleted_at')->where('id', $refId)
                ->first(['id', 'Ref', 'date', 'provider_id', 'company_id', 'GrandTotal', 'paid_amount']);
            if (!$row) {
                return null;
            }
            $party = Provider::where('id', $row->provider_id)->first(['name', 'phone']);
            $items = DB::table('purchase_details')
                ->leftJoin('products', 'products.id', '=', 'purchase_details.product_id')
                ->where('purchase_details.purchase_id', $refId)
                ->get(['products.name as name', 'purchase_details.quantity', DB::raw('purchase_details.cost as price'), 'purchase_details.total']);
        }

        $company = Company::find($row->company_id);
        $html    = self::html($type, $row, $party, $items, $company);

        $dir = public_path(self::PROOF_DIR);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        // Drop prior auto invoices for this ref (file + row) — manual photos are left untouched.
        $prev = CreditAttachment::where('type', $type)->where('ref_id', $refId)->where('note', self::AUTO_NOTE)->get();
        foreach ($prev as $p) {
            $fp = public_path(self::PROOF_DIR . '/' . $p->file_path);
            if (is_file($fp)) {
                @unlink($fp);
            }
            $p->delete();
        }

        $filename = 'c' . (int) $row->company_id . '_inv' . $refId . '_' . rand(11111111, 99999999) . '.pdf';
        $pdf = PDF::loadHTML($html);
        file_put_contents($dir . '/' . $filename, $pdf->output());

        $a = CreditAttachment::create([
            'type'          => $type,
            'ref_id'        => $refId,
            'file_path'     => $filename,
            'original_name' => 'Invoice-' . $row->Ref . '.pdf',
            'note'          => self::AUTO_NOTE,
            'user_id'       => $userId,
        ]);

        return [
            'id'   => $a->id,
            'url'  => self::PROOF_DIR . '/' . $a->file_path,
            'name' => $a->original_name,
            'note' => $a->note,
            'at'   => (string) $a->created_at,
        ];
    }

    /** Regenerate only when this sale/purchase already has an auto invoice (used after Pay due). */
    public static function refreshIfExists(string $type, int $refId, $userId = null): void
    {
        $has = CreditAttachment::where('type', $type)->where('ref_id', $refId)->where('note', self::AUTO_NOTE)->exists();
        if ($has) {
            self::generate($type, $refId, $userId);
        }
    }

    /**
     * Build + save a PDF RECEIPT for ONE payment (type 'sale_payment' | 'purchase_payment',
     * ref_id = the payment id). Shows that payment's amount + the running balance after it.
     * Replaces any prior auto receipt for the same payment. Returns the attachment array, or null.
     */
    public static function receipt(string $payType, int $paymentId, $userId = null): ?array
    {
        $isSale = $payType === 'sale_payment';

        if ($isSale) {
            $pay = PaymentSale::where('id', $paymentId)->first(['id', 'sale_id', 'montant', 'date', 'Reglement', 'Ref']);
            if (!$pay) {
                return null;
            }
            $parent = Sale::whereNull('deleted_at')->where('id', $pay->sale_id)->first(['id', 'Ref', 'client_id', 'company_id', 'GrandTotal']);
            if (!$parent) {
                return null;
            }
            $party = Client::where('id', $parent->client_id)->first(['name', 'phone']);
            $cum   = (float) PaymentSale::where('sale_id', $pay->sale_id)->whereNull('deleted_at')->where('id', '<=', $paymentId)->sum('montant');
        } else {
            $pay = PaymentPurchase::where('id', $paymentId)->first(['id', 'purchase_id', 'montant', 'date', 'Reglement', 'Ref']);
            if (!$pay) {
                return null;
            }
            $parent = Purchase::whereNull('deleted_at')->where('id', $pay->purchase_id)->first(['id', 'Ref', 'provider_id', 'company_id', 'GrandTotal']);
            if (!$parent) {
                return null;
            }
            $party = Provider::where('id', $parent->provider_id)->first(['name', 'phone']);
            $cum   = (float) PaymentPurchase::where('purchase_id', $pay->purchase_id)->whereNull('deleted_at')->where('id', '<=', $paymentId)->sum('montant');
        }

        $company        = Company::find($parent->company_id);
        $total          = (float) $parent->GrandTotal;
        $remainingAfter = $total - $cum;
        $html           = self::receiptHtml($isSale, $pay, $parent, $party, $company, $total, $cum, $remainingAfter);

        $dir = public_path(self::PROOF_DIR);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        // Replace any prior auto receipt for this exact payment.
        $prev = CreditAttachment::where('type', $payType)->where('ref_id', $paymentId)->where('note', self::RECEIPT_NOTE)->get();
        foreach ($prev as $p) {
            $fp = public_path(self::PROOF_DIR . '/' . $p->file_path);
            if (is_file($fp)) {
                @unlink($fp);
            }
            $p->delete();
        }

        $filename = 'c' . (int) $parent->company_id . '_rcpt' . $paymentId . '_' . rand(11111111, 99999999) . '.pdf';
        $pdf = PDF::loadHTML($html);
        file_put_contents($dir . '/' . $filename, $pdf->output());

        $a = CreditAttachment::create([
            'type'          => $payType,
            'ref_id'        => $paymentId,
            'file_path'     => $filename,
            'original_name' => 'Receipt-' . ($pay->Ref ?: $paymentId) . '.pdf',
            'note'          => self::RECEIPT_NOTE,
            'user_id'       => $userId,
        ]);

        return [
            'id'   => $a->id,
            'url'  => self::PROOF_DIR . '/' . $a->file_path,
            'name' => $a->original_name,
            'note' => $a->note,
            'at'   => (string) $a->created_at,
        ];
    }

    private static function receiptHtml($isSale, $pay, $parent, $party, $company, $total, $cum, $remainingAfter): string
    {
        $coName    = $company ? e($company->name) : 'Receipt';
        $coPhone   = $company ? e($company->phone) : '';
        $partyKind = $isSale ? 'Customer' : 'Supplier';
        $partyName = $party ? e($party->name) : '—';
        $partyPh   = $party && $party->phone ? e($party->phone) : '';
        $cur       = trim((string) (optional(auth()->user())->currency ?? ''));
        $pre       = $cur !== '' ? ($cur . ' ') : '';
        $fmt       = fn ($n) => number_format((float) $n, 2);
        $received  = (float) $pay->montant;
        $method    = e((string) ($pay->Reglement ?: '—'));
        $rcptNo    = e((string) ($pay->Ref ?: $pay->id));

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>
            * { font-family: DejaVu Sans, sans-serif; }
            body { color:#222; font-size:12px; margin:0; }
            .inv { padding:24px; }
            .co { font-size:20px; font-weight:bold; color:#111; }
            .co-sub { color:#666; font-size:11px; }
            .title { margin-top:10px; font-size:13px; font-weight:bold; color:#1f9d55; letter-spacing:.5px; }
            .meta { margin:12px 0; width:100%; }
            .meta td { padding:2px 0; font-size:11px; }
            .meta .k { color:#888; width:90px; }
            .amt { margin:14px 0; padding:12px 14px; background:#eafaf0; border:1px solid #bfe9cf; border-radius:8px; }
            .amt .lbl { color:#1f7a44; font-size:11px; text-transform:uppercase; }
            .amt .big { font-size:22px; font-weight:bold; color:#1f9d55; }
            .tot { margin-top:6px; width:100%; }
            .tot td { padding:4px 8px; font-size:12px; }
            .tot .lbl { text-align:right; color:#666; }
            .tot .val { text-align:right; width:150px; font-weight:bold; }
            .due .val { color:#c0392b; }
            .foot { margin-top:20px; color:#999; font-size:10px; border-top:1px dashed #ddd; padding-top:8px; }
        </style></head><body><div class="inv">
            <div class="co">' . $coName . '</div>
            <div class="co-sub">' . $coPhone . '</div>
            <div class="title">PAYMENT RECEIPT</div>
            <table class="meta">
                <tr><td class="k">Receipt #</td><td>' . $rcptNo . '</td><td class="k">Date</td><td>' . e(substr((string) $pay->date, 0, 10)) . '</td></tr>
                <tr><td class="k">Against invoice</td><td>' . e($parent->Ref) . '</td><td class="k">Method</td><td>' . $method . '</td></tr>
                <tr><td class="k">' . $partyKind . '</td><td>' . $partyName . '</td><td class="k">Phone</td><td>' . $partyPh . '</td></tr>
            </table>
            <div class="amt">
                <div class="lbl">' . ($isSale ? 'Amount received' : 'Amount paid') . '</div>
                <div class="big">' . $pre . $fmt($received) . '</div>
            </div>
            <table class="tot">
                <tr><td class="lbl">Grand Total</td><td class="val">' . $pre . $fmt($total) . '</td></tr>
                <tr><td class="lbl">Paid to date</td><td class="val">' . $pre . $fmt($cum) . '</td></tr>
                <tr class="due"><td class="lbl">Remaining after this payment</td><td class="val">' . $pre . $fmt($remainingAfter) . '</td></tr>
            </table>
            <div class="foot">Receipt for a single payment against the above credit invoice.</div>
        </div></body></html>';
    }

    private static function html($type, $row, $party, $items, $company): string
    {
        $isSale    = $type === 'sale';
        $total     = (float) $row->GrandTotal;
        $paid      = (float) $row->paid_amount;
        $due       = $total - $paid;
        $partyKind = $isSale ? 'Customer' : 'Supplier';
        $title     = $isSale ? 'SALE INVOICE (CREDIT)' : 'PURCHASE INVOICE (CREDIT)';
        $coName    = $company ? e($company->name) : 'Invoice';
        $coPhone   = $company ? e($company->phone) : '';
        $partyName = $party ? e($party->name) : '—';
        $partyPh   = $party && $party->phone ? e($party->phone) : '';
        $cur       = trim((string) (optional(auth()->user())->currency ?? ''));
        $pre       = $cur !== '' ? ($cur . ' ') : '';
        $fmt       = fn ($n) => number_format((float) $n, 2);

        $lines = '';
        foreach ($items as $i => $it) {
            $qty = rtrim(rtrim(number_format((float) $it->quantity, 2), '0'), '.');
            $lines .= '<tr>'
                . '<td>' . ($i + 1) . '</td>'
                . '<td>' . e($it->name ?? '—') . '</td>'
                . '<td class="r">' . $qty . '</td>'
                . '<td class="r">' . $fmt($it->price) . '</td>'
                . '<td class="r">' . $fmt($it->total) . '</td>'
                . '</tr>';
        }
        if ($lines === '') {
            $lines = '<tr><td colspan="5" class="muted">No line items.</td></tr>';
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>
            * { font-family: DejaVu Sans, sans-serif; }
            body { color:#222; font-size:12px; margin:0; }
            .inv { padding:24px; }
            .co { font-size:20px; font-weight:bold; color:#111; }
            .co-sub { color:#666; font-size:11px; }
            .title { margin-top:10px; font-size:13px; font-weight:bold; color:#7c4dff; letter-spacing:.5px; }
            .meta { margin:12px 0; width:100%; }
            .meta td { padding:2px 0; font-size:11px; }
            .meta .k { color:#888; width:70px; }
            table.items { width:100%; border-collapse:collapse; margin-top:8px; }
            table.items th { background:#f3f1fb; color:#555; text-align:left; padding:6px 8px; font-size:10px; text-transform:uppercase; }
            table.items td { padding:6px 8px; border-bottom:1px solid #eee; }
            .r { text-align:right; }
            .muted { color:#999; text-align:center; }
            .tot { margin-top:14px; width:100%; }
            .tot td { padding:4px 8px; font-size:12px; }
            .tot .lbl { text-align:right; color:#666; }
            .tot .val { text-align:right; width:140px; font-weight:bold; }
            .due .val { color:#c0392b; font-size:14px; }
            .foot { margin-top:20px; color:#999; font-size:10px; border-top:1px dashed #ddd; padding-top:8px; }
        </style></head><body><div class="inv">
            <div class="co">' . $coName . '</div>
            <div class="co-sub">' . $coPhone . '</div>
            <div class="title">' . $title . '</div>
            <table class="meta">
                <tr><td class="k">Invoice #</td><td>' . e($row->Ref) . '</td><td class="k">Date</td><td>' . e(substr((string) $row->date, 0, 10)) . '</td></tr>
                <tr><td class="k">' . $partyKind . '</td><td>' . $partyName . '</td><td class="k">Phone</td><td>' . $partyPh . '</td></tr>
            </table>
            <table class="items">
                <thead><tr><th>#</th><th>Item</th><th class="r">Qty</th><th class="r">Price</th><th class="r">Total</th></tr></thead>
                <tbody>' . $lines . '</tbody>
            </table>
            <table class="tot">
                <tr><td class="lbl">Grand Total</td><td class="val">' . $pre . $fmt($total) . '</td></tr>
                <tr><td class="lbl">Paid</td><td class="val">' . $pre . $fmt($paid) . '</td></tr>
                <tr class="due"><td class="lbl">Remaining (Credit)</td><td class="val">' . $pre . $fmt($due) . '</td></tr>
            </table>
            <div class="foot">Auto-generated as proof of the credit balance (reflects payments up to the generated date).</div>
        </div></body></html>';
    }
}
