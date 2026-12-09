<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * The original scanned bill kept for record-keeping (see the bill_attachments migration).
 * Company-scoped via BelongsToCompany; the raw file lives privately under storage/app/bill_scans/.
 */
class BillAttachment extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'record_type', 'record_id', 'file_path',
        'original_name', 'mime', 'size', 'user_id',
    ];

    protected $casts = [
        'record_id' => 'integer',
        'size'      => 'integer',
        'user_id'   => 'integer',
    ];

    /**
     * Keep a scanned bill (raw JPEG bytes) privately + create a PENDING row to be linked to the
     * record it becomes. Used by the phone bill-scan path. Best-effort → returns the id or null.
     */
    public static function storePendingBinary(string $binary, $companyId, $userId = null, string $mime = 'image/jpeg', ?string $originalName = null): ?int
    {
        try {
            $name = 'bill_' . ($companyId ?: 'x') . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.jpg';
            \Storage::disk('local')->put('bill_scans/' . $name, $binary);
            $a = new static;
            $a->company_id    = $companyId;
            $a->record_type   = 'pending';
            $a->record_id     = null;
            $a->file_path     = 'bill_scans/' . $name;
            $a->original_name = $originalName;
            $a->mime          = $mime;
            $a->size          = strlen($binary);
            $a->user_id       = $userId;
            $a->save();
            return $a->id;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
