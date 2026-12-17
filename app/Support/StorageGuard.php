<?php

namespace App\Support;

use App\Models\Company;

/**
 * Enforce a shop's storage limit on new FILE uploads (product images, proofs, bill scans) — the
 * things that actually fill storage. Core POS (sales, products without a photo, etc.) is never
 * touched.
 *
 * FAIL-OPEN by design: it only blocks when the daily usage snapshot (companies.storage_used_mb)
 * clearly shows the shop is at/over its limit. If usage was never measured, there is no limit, or
 * anything errors, it returns "not full" so it can NEVER wrongly block a shop. The once-a-day
 * recompute keeps the snapshot fresh, so a shop that fills up is caught within a day and then
 * blocked; the super-admin "Increase storage" button instantly frees them.
 */
class StorageGuard
{
    /** Is this company at/over its storage limit (per the last measurement)? */
    public static function isFull(?int $companyId): bool
    {
        if (!$companyId) return false;
        try {
            $c = Company::withoutGlobalScopes()->find($companyId);
            if (!$c) return false;
            $limit = (int) $c->storageLimitMb();
            $used  = (int) ($c->storage_used_mb ?? 0);
            // No limit set, or never measured -> never block (fail-open).
            if ($limit <= 0 || $used <= 0) return false;
            return $used >= $limit;
        } catch (\Throwable $e) {
            return false; // never let the guard itself break an upload
        }
    }

    /** A clear, shop-friendly message for a blocked upload. */
    public static function message(?int $companyId): string
    {
        $limit = 'your plan limit';
        try {
            $c = $companyId ? Company::withoutGlobalScopes()->find($companyId) : null;
            if ($c) $limit = StorageMeter::human((int) $c->storageLimitMb());
        } catch (\Throwable $e) { /* use the default label */ }

        return "Storage full ({$limit}). Delete some photos/files, or ask your provider to increase "
             . "storage. You can still add this item without a photo.";
    }
}
