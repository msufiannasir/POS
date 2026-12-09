<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Traits\BelongsToCompany;

class CreditAttachment extends Model
{
    use BelongsToCompany;

    protected $table = 'credit_attachments';

    protected $fillable = [
        'company_id', 'type', 'ref_id', 'file_path', 'original_name', 'note', 'user_id',
    ];

    /**
     * Keep a scanned bill (raw JPEG bytes) as a PENDING payment-proof attachment (saved into the
     * public credit-proofs dir, so it shows in the sale's "Payment Proof" card once linked). The
     * returned id rides with the scan handoff; PosController re-types it to 'sale' when the sale is
     * created. Best-effort → returns the id or null.
     */
    public static function storePendingBill(string $jpeg, $companyId, $userId = null): ?int
    {
        try {
            $dir = public_path('/images/credit_proofs');
            if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
            $name = 'billscan_' . ($companyId ?: 'x') . '_' . time() . '_' . substr(md5(uniqid('', true)), 0, 6) . '.jpg';
            file_put_contents($dir . '/' . $name, $jpeg);
            $a = new static;
            $a->company_id    = $companyId;
            $a->type          = 'bill_pending';   // not returned by the proof list until linked to a sale
            $a->ref_id        = 0;
            $a->file_path     = $name;
            $a->original_name = 'Scanned bill';
            $a->note          = 'Scanned bill';
            $a->user_id       = $userId;
            $a->save();
            return $a->id;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
