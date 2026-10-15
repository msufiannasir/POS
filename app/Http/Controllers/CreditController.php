<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Models\Purchase;
use App\Models\PaymentSale;
use App\Models\PaymentPurchase;
use App\Models\CreditAttachment;
use App\Models\Client;
use App\Models\Provider;
use App\Models\Company;
use Illuminate\Http\Request;
use Intervention\Image\ImageManagerStatic as Image;
use DB;
use PDF;

/**
 * Credit (udhaar) history + proof images.
 *  - A credit SALE    = a completed sale where the customer still owes (paid < total).
 *  - A credit PURCHASE = a received purchase where we still owe the supplier.
 * Each row carries its full payment timeline and any proof images (signed slips, etc).
 */
class CreditController extends BaseController
{
    private $PROOF_DIR = '/images/credit_proofs';

    //-------------- Credit SALES history ---------------\\
    public function sales_history(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Sale::class);

        // Retention: drop credit proofs older than 30 days (once/day — the Hostinger cron is empty).
        \App\Support\CreditProofPurge::runOncePerDay();

        $sales = Sale::whereNull('deleted_at')
            ->where('statut', 'completed')
            ->whereIn('payment_statut', ['unpaid', 'partial'])
            ->whereRaw('(GrandTotal - paid_amount) > 0.009')
            ->orderBy('date', 'desc')
            ->limit(500)
            ->get(['id', 'Ref', 'date', 'client_id', 'GrandTotal', 'paid_amount', 'payment_statut']);

        $saleIds   = $sales->pluck('id')->all();
        $clientIds = $sales->pluck('client_id')->filter()->unique()->all();

        $clients  = Client::whereIn('id', $clientIds)->get(['id', 'name', 'phone'])->keyBy('id');
        $payments = $this->withPaymentAttachments($this->paymentsBySale($saleIds), 'sale_payment');
        $atts     = $this->attachmentsFor('sale', $saleIds);

        $data = $sales->map(function ($s) use ($clients, $payments, $atts) {
            $c = $clients->get($s->client_id);
            return [
                'id'          => $s->id,
                'Ref'         => $s->Ref,
                'date'        => $s->date,
                'party'       => $c ? $c->name : '—',
                'phone'       => $c ? $c->phone : null,
                'total'       => round($s->GrandTotal, 2),
                'paid'        => round($s->paid_amount, 2),
                'due'         => round($s->GrandTotal - $s->paid_amount, 2),
                'status'      => $s->payment_statut,
                'payments'    => $payments->get($s->id, collect())->values(),
                'attachments' => $atts->get($s->id, collect())->values(),
            ];
        });

        return response()->json(['success' => true, 'rows' => $data]);
    }

    //-------------- Credit PURCHASES history ---------------\\
    public function purchases_history(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Purchase::class);

        // Retention: drop credit proofs older than 30 days (once/day — the Hostinger cron is empty).
        \App\Support\CreditProofPurge::runOncePerDay();

        $purchases = Purchase::whereNull('deleted_at')
            ->where('statut', 'received')
            ->whereIn('payment_statut', ['unpaid', 'partial'])
            ->whereRaw('(GrandTotal - paid_amount) > 0.009')
            ->orderBy('date', 'desc')
            ->limit(500)
            ->get(['id', 'Ref', 'date', 'provider_id', 'GrandTotal', 'paid_amount', 'payment_statut']);

        $ids         = $purchases->pluck('id')->all();
        $providerIds = $purchases->pluck('provider_id')->filter()->unique()->all();

        $providers = Provider::whereIn('id', $providerIds)->get(['id', 'name', 'phone'])->keyBy('id');
        $payments  = $this->withPaymentAttachments($this->paymentsByPurchase($ids), 'purchase_payment');
        $atts      = $this->attachmentsFor('purchase', $ids);

        $data = $purchases->map(function ($p) use ($providers, $payments, $atts) {
            $v = $providers->get($p->provider_id);
            return [
                'id'          => $p->id,
                'Ref'         => $p->Ref,
                'date'        => $p->date,
                'party'       => $v ? $v->name : '—',
                'phone'       => $v ? $v->phone : null,
                'total'       => round($p->GrandTotal, 2),
                'paid'        => round($p->paid_amount, 2),
                'due'         => round($p->GrandTotal - $p->paid_amount, 2),
                'status'      => $p->payment_statut,
                'payments'    => $payments->get($p->id, collect())->values(),
                'attachments' => $atts->get($p->id, collect())->values(),
            ];
        });

        return response()->json(['success' => true, 'rows' => $data]);
    }

    //-------------- Upload one or more proof images ---------------\\
    public function upload(Request $request)
    {
        $request->validate([
            'type'     => 'required|in:sale,purchase,sale_payment,purchase_payment',
            'ref_id'   => 'required|integer',
            'images'   => 'required|array|min:1',
            'images.*' => 'image|max:8192',   // 8 MB each
            'note'     => 'nullable|string|max:500',
        ]);

        $type  = $request->type;
        $refId = (int) $request->ref_id;

        // Authorize on the sale/purchase side; confirm the target row belongs to THIS tenant.
        $saleSide = ($type === 'sale' || $type === 'sale_payment');
        $this->authorizeForUser($request->user('api'), 'update', $saleSide ? Sale::class : Purchase::class);
        $this->assertRefExists($type, $refId);

        $dir = public_path($this->PROOF_DIR);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $saved = [];
        foreach ($request->file('images', []) as $img) {
            if (!$img || !$img->isValid()) {
                continue;
            }
            $ext = strtolower($img->getClientOriginalExtension());
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true)) {
                continue;
            }
            $filename = \App\Support\Tenant::assetName($img->getClientOriginalName());
            // Cap the long edge so proofs stay legible without storing huge phone photos.
            $resize = Image::make($img->getRealPath());
            $resize->resize(1400, 1400, function ($c) {
                $c->aspectRatio();
                $c->upsize();
            });
            $resize->save($dir . '/' . $filename, 82);

            $a = CreditAttachment::create([
                'type'          => $type,
                'ref_id'        => $refId,
                'file_path'     => $filename,
                'original_name' => $img->getClientOriginalName(),
                'note'          => $request->note,
                'user_id'       => optional($request->user('api'))->id,
            ]);
            $saved[] = $this->attachmentJson($a);
        }

        return response()->json(['success' => true, 'attachments' => $saved]);
    }

    //-------------- List attachments for one sale/purchase/payment (refresh after upload) ---------------\\
    public function attachments(Request $request, $type, $id)
    {
        abort_unless(in_array($type, ['sale', 'purchase', 'sale_payment', 'purchase_payment'], true), 404);
        $saleSide = ($type === 'sale' || $type === 'sale_payment');
        $this->authorizeForUser($request->user('api'), 'view', $saleSide ? Sale::class : Purchase::class);

        $rows = CreditAttachment::where('type', $type)->where('ref_id', (int) $id)
            ->orderBy('id', 'desc')->get()
            ->map(fn ($a) => $this->attachmentJson($a));

        return response()->json(['success' => true, 'attachments' => $rows]);
    }

    //-------------- Delete a proof image ---------------\\
    public function delete_attachment(Request $request, $id)
    {
        $a = CreditAttachment::where('id', (int) $id)->first();
        if (!$a) {
            return response()->json(['success' => false, 'message' => 'Attachment not found.'], 404);
        }
        $saleSide = ($a->type === 'sale' || $a->type === 'sale_payment');
        $this->authorizeForUser($request->user('api'), 'update', $saleSide ? Sale::class : Purchase::class);

        $path = public_path($this->PROOF_DIR . '/' . $a->file_path);
        if (is_file($path)) {
            @unlink($path);
        }
        $a->delete();

        return response()->json(['success' => true]);
    }

    //-------------- Auto-generate the invoice as a PDF proof ---------------\\
    // Builds the sale/purchase invoice (showing Total / Paid / Remaining) as a PDF and stores it
    // as a proof attachment — so every credit transaction always has a document on file.
    public function generate_invoice(Request $request)
    {
        $request->validate([
            'type'   => 'required|in:sale,purchase',
            'ref_id' => 'required|integer',
        ]);
        $type  = $request->type;
        $refId = (int) $request->ref_id;

        if ($type === 'sale') {
            $this->authorizeForUser($request->user('api'), 'update', Sale::class);
            abort_unless(Sale::whereNull('deleted_at')->where('id', $refId)->exists(), 404, 'Sale not found.');
        } else {
            $this->authorizeForUser($request->user('api'), 'update', Purchase::class);
            abort_unless(Purchase::whereNull('deleted_at')->where('id', $refId)->exists(), 404, 'Purchase not found.');
        }

        $a = \App\Support\CreditInvoice::generate($type, $refId, optional($request->user('api'))->id);
        if (!$a) {
            return response()->json(['success' => false, 'message' => 'Could not build the invoice.'], 422);
        }

        return response()->json(['success' => true, 'attachment' => $a]);
    }

    //-------------- Generate a PDF receipt for ONE payment ---------------\\
    public function generate_receipt(Request $request)
    {
        $request->validate([
            'type'   => 'required|in:sale_payment,purchase_payment',
            'ref_id' => 'required|integer',   // payment id
        ]);
        $type      = $request->type;
        $paymentId = (int) $request->ref_id;

        $this->authorizeForUser($request->user('api'), 'update', $type === 'sale_payment' ? Sale::class : Purchase::class);
        $this->assertRefExists($type, $paymentId);

        $a = \App\Support\CreditInvoice::receipt($type, $paymentId, optional($request->user('api'))->id);
        if (!$a) {
            return response()->json(['success' => false, 'message' => 'Could not build the receipt.'], 422);
        }

        return response()->json(['success' => true, 'attachment' => $a]);
    }

    //-------------- Build a WhatsApp due-reminder message for a credit sale/purchase ---------------\\
    // Returns { phone, message } — the frontend opens a free wa.me link with it (no API/cost).
    // If an editable SMS template named 'credit_reminder' exists it is used; else a sensible default.
    public function whatsapp(Request $request)
    {
        $request->validate([
            'type'   => 'required|in:sale,purchase',
            'ref_id' => 'required|integer',
        ]);
        $type  = $request->type;
        $refId = (int) $request->ref_id;

        if ($type === 'sale') {
            $this->authorizeForUser($request->user('api'), 'view', Sale::class);
            $row = Sale::whereNull('deleted_at')->where('id', $refId)
                ->first(['id', 'Ref', 'date', 'client_id', 'company_id', 'GrandTotal', 'paid_amount', 'customer_phone', 'customer_name']);
            if (!$row) {
                return response()->json(['success' => false, 'message' => 'Sale not found.'], 404);
            }
            $party = Client::where('id', $row->client_id)->first(['name', 'phone']);
            // Invoice phone first (typed on the sale), else the customer's saved phone.
            $phone = trim((string) ($row->customer_phone ?: ($party ? $party->phone : '')));
        } else {
            $this->authorizeForUser($request->user('api'), 'view', Purchase::class);
            $row = Purchase::whereNull('deleted_at')->where('id', $refId)
                ->first(['id', 'Ref', 'date', 'provider_id', 'company_id', 'GrandTotal', 'paid_amount']);
            if (!$row) {
                return response()->json(['success' => false, 'message' => 'Purchase not found.'], 404);
            }
            $party = Provider::where('id', $row->provider_id)->first(['name', 'phone']);
            $phone = $party ? trim((string) $party->phone) : '';
        }

        if ($phone === '' || $phone === 'null') {
            return response()->json(['success' => false, 'message' => 'No phone number on file for this ' . ($type === 'sale' ? 'customer' : 'supplier') . '.'], 422);
        }

        $company = Company::find($row->company_id);
        $cur     = trim((string) (optional($request->user('api'))->currency ?? ''));
        $pre     = $cur !== '' ? ($cur . ' ') : '';
        $fmt     = fn ($n) => number_format((float) $n, 2);
        $total   = (float) $row->GrandTotal;
        $paid    = (float) $row->paid_amount;
        $due     = $total - $paid;
        $co      = $company ? $company->name : 'Our shop';
        $name    = ($type === 'sale' ? ($row->customer_name ?: '') : '');
        if ($name === '') { $name = $party ? ($party->name ?: '') : ''; }
        if ($name === '') { $name = ($type === 'sale' ? 'Customer' : 'Supplier'); }
        $date    = substr((string) $row->date, 0, 10);

        $tpl = \App\Models\SMSMessage::where('name', 'credit_reminder')->first();
        if ($tpl && trim((string) $tpl->text) !== '') {
            $message = str_replace(
                ['{business_name}', '{contact_name}', '{invoice_number}', '{date}', '{total_amount}', '{paid_amount}', '{due_amount}'],
                [$co, $name, $row->Ref, $date, $pre . $fmt($total), $pre . $fmt($paid), $pre . $fmt($due)],
                $tpl->text
            );
        } else {
            $message = $co . "\n\n"
                . "Dear " . $name . ",\n"
                . ($type === 'sale'
                    ? "This is a friendly reminder for invoice " . $row->Ref . " dated " . $date . ".\n\n"
                    : "Payment reminder for our purchase " . $row->Ref . " dated " . $date . ".\n\n")
                . "Total: " . $pre . $fmt($total) . "\n"
                . "Paid: " . $pre . $fmt($paid) . "\n"
                . "Remaining: " . $pre . $fmt($due) . "\n\n"
                . ($type === 'sale' ? "Kindly clear the remaining balance at your convenience. Thank you!" : "Please arrange the remaining payment. Thank you!");
        }

        // No-stored-PDF policy (Nov 2 2026): WhatsApp reminders are TEXT ONLY — no stored PDF, no
        // public link. The cashier downloads the invoice on demand and attaches it manually.
        // (Credit "proof" PDFs are still generated at checkout / pay-due and kept for 30 days.)

        return response()->json(['success' => true, 'phone' => $phone, 'message' => $message]);
    }

    // ---------------- helpers ----------------
    // Attach each payment's own proof images (type 'sale_payment' / 'purchase_payment', ref_id = payment id).
    private function withPaymentAttachments($payments, string $payType)
    {
        $payIds = $payments->flatten(1)->pluck('id')->filter()->all();
        $byPay  = $this->attachmentsFor($payType, $payIds);
        return $payments->map(fn ($grp) => $grp->map(function ($p) use ($byPay) {
            $p['attachments'] = $byPay->get($p['id'], collect())->values();
            return $p;
        })->values());
    }

    private function assertRefExists(string $type, int $refId): void
    {
        switch ($type) {
            case 'sale':             abort_unless(Sale::whereNull('deleted_at')->where('id', $refId)->exists(), 404, 'Sale not found.'); break;
            case 'purchase':         abort_unless(Purchase::whereNull('deleted_at')->where('id', $refId)->exists(), 404, 'Purchase not found.'); break;
            case 'sale_payment':     abort_unless(PaymentSale::where('id', $refId)->exists(), 404, 'Payment not found.'); break;
            case 'purchase_payment': abort_unless(PaymentPurchase::where('id', $refId)->exists(), 404, 'Payment not found.'); break;
            default:                 abort(404);
        }
    }

    private function paymentsBySale(array $saleIds)
    {
        if (empty($saleIds)) {
            return collect();
        }
        return PaymentSale::whereIn('payment_sales.sale_id', $saleIds)
            ->whereNull('payment_sales.deleted_at')
            ->leftJoin('users', 'users.id', '=', 'payment_sales.user_id')
            ->leftJoin('accounts', 'accounts.id', '=', 'payment_sales.account_id')
            ->orderBy('payment_sales.date', 'asc')
            ->orderBy('payment_sales.id', 'asc')
            ->get([
                'payment_sales.id', 'payment_sales.sale_id', 'payment_sales.montant', 'payment_sales.date',
                'payment_sales.Reglement', 'payment_sales.created_at',
                'users.username as user', 'accounts.account_name as account',
            ])
            ->groupBy('sale_id')   // group FIRST (the mapped rows no longer carry sale_id)
            ->map(fn ($grp) => $grp->map(fn ($p) => [
                'id'      => $p->id,
                'amount'  => round($p->montant, 2),
                'date'    => $p->date,
                'method'  => $p->Reglement,
                'account' => $p->account,
                'user'    => $p->user,
            ])->values());
    }

    private function paymentsByPurchase(array $ids)
    {
        if (empty($ids)) {
            return collect();
        }
        return PaymentPurchase::whereIn('payment_purchases.purchase_id', $ids)
            ->whereNull('payment_purchases.deleted_at')
            ->leftJoin('users', 'users.id', '=', 'payment_purchases.user_id')
            ->leftJoin('accounts', 'accounts.id', '=', 'payment_purchases.account_id')
            ->orderBy('payment_purchases.date', 'asc')
            ->orderBy('payment_purchases.id', 'asc')
            ->get([
                'payment_purchases.id', 'payment_purchases.purchase_id', 'payment_purchases.montant', 'payment_purchases.date',
                'payment_purchases.Reglement', 'payment_purchases.created_at',
                'users.username as user', 'accounts.account_name as account',
            ])
            ->groupBy('purchase_id')   // group FIRST (the mapped rows no longer carry purchase_id)
            ->map(fn ($grp) => $grp->map(fn ($p) => [
                'id'      => $p->id,
                'amount'  => round($p->montant, 2),
                'date'    => $p->date,
                'method'  => $p->Reglement,
                'account' => $p->account,
                'user'    => $p->user,
            ])->values());
    }

    private function attachmentsFor(string $type, array $ids)
    {
        if (empty($ids)) {
            return collect();
        }
        return CreditAttachment::where('type', $type)->whereIn('ref_id', $ids)
            ->orderBy('id', 'desc')->get()
            ->map(fn ($a) => array_merge($this->attachmentJson($a), ['ref_id' => $a->ref_id]))
            ->groupBy('ref_id');
    }

    private function attachmentJson(CreditAttachment $a): array
    {
        return [
            'id'   => $a->id,
            'url'  => $this->PROOF_DIR . '/' . $a->file_path,
            'name' => $a->original_name,
            'note' => $a->note,
            'at'   => (string) $a->created_at,
        ];
    }
}
