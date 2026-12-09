<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use App\Models\Company;

/**
 * Per-shop storage usage meter (super-admin SaaS command center, Phase 1).
 *
 * Counts, per company: DB footprint (estimated) + ALL uploaded files
 * (bill scans, credit/payment proofs, product images, invoices).
 *
 * Designed to run ONCE PER DAY (command `storage:recompute`, or piggy-backed on the backup job)
 * and write a snapshot to companies.storage_used_mb / storage_calculated_at — the super-admin
 * panel reads that snapshot, never a live `du` on page load.
 *
 * Every contributor is wrapped in try/catch so a missing table/column/dir never breaks the total.
 * DB sizing on the shared cloud DB is an ESTIMATE (one multi-tenant DB → apportioned per company
 * by row counts × avg row length); on a desktop single-shop DB it is effectively the whole DB.
 */
class StorageMeter
{
    /** Tenant tables used to estimate a company's DB footprint (company_id-scoped rows). */
    private const DB_TABLES = [
        'products', 'product_variants', 'sales', 'sale_details', 'purchases', 'purchase_details',
        'quotations', 'quotation_details', 'clients', 'sale_returns', 'sale_return_details',
        'payment_sales', 'payment_purchases', 'activity_logs', 'stock_movements',
        'credit_attachments', 'bill_attachments', 'mobile_activity_logs',
    ];

    /**
     * Compute usage for one company. Returns bytes breakdown.
     * @return array{db:int, files:int, total:int}
     */
    public static function usedBytes(int $companyId): array
    {
        $db    = self::dbBytes($companyId);
        $files = self::fileBytes($companyId);
        return ['db' => $db, 'files' => $files, 'total' => $db + $files];
    }

    /** Recompute + persist the snapshot (storage_used_mb + storage_calculated_at). Returns MB used. */
    public static function recompute(int $companyId): int
    {
        $bytes = self::usedBytes($companyId)['total'];
        $mb    = (int) ceil($bytes / (1024 * 1024));
        try {
            DB::table('companies')->where('id', $companyId)->update([
                'storage_used_mb'       => $mb,
                'storage_calculated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // leave the old snapshot; a later run retries
        }
        return $mb;
    }

    // ---------------- DB footprint (estimated per company) ----------------

    private static function dbBytes(int $companyId): int
    {
        $total = 0;
        try {
            // avg_row_length per table for the CURRENT database.
            $rows = DB::select(
                'SELECT TABLE_NAME, AVG_ROW_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
            );
            $avg = [];
            foreach ($rows as $r) {
                $avg[strtolower($r->TABLE_NAME)] = (int) $r->AVG_ROW_LENGTH;
            }

            foreach (self::DB_TABLES as $table) {
                if (!isset($avg[$table]) || $avg[$table] <= 0) {
                    continue;
                }
                try {
                    $count = DB::table($table)->where('company_id', $companyId)->count();
                } catch (\Throwable $e) {
                    continue; // table has no company_id or doesn't exist here
                }
                $total += $count * $avg[$table];
            }
        } catch (\Throwable $e) {
            // information_schema unavailable → DB portion unknown; return what we have
        }
        return $total;
    }

    // ---------------- Uploaded files ----------------

    private static function fileBytes(int $companyId): int
    {
        return self::billScanBytes($companyId)
            + self::creditProofBytes($companyId)
            + self::productImageBytes($companyId);
    }

    /** Bill scans: the size (bytes) is stored on the row — no disk access needed. */
    private static function billScanBytes(int $companyId): int
    {
        try {
            return (int) DB::table('bill_attachments')->where('company_id', $companyId)->sum('size');
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** Credit / payment proofs: files under public/images/credit_proofs/<file_path>. */
    private static function creditProofBytes(int $companyId): int
    {
        $bytes = 0;
        try {
            $dir = public_path('images/credit_proofs');
            $names = DB::table('credit_attachments')->where('company_id', $companyId)
                ->pluck('file_path');
            foreach ($names as $name) {
                if (!$name) continue;
                $f = $dir . DIRECTORY_SEPARATOR . basename($name);
                if (is_file($f)) $bytes += (int) @filesize($f);
            }
        } catch (\Throwable $e) {
            // skip
        }
        return $bytes;
    }

    /** Product images: files under public/images/products/<image> for this company's products. */
    private static function productImageBytes(int $companyId): int
    {
        $bytes = 0;
        try {
            $dir = public_path('images/products');
            $names = DB::table('products')->where('company_id', $companyId)
                ->whereNotNull('image')->where('image', '!=', '')
                ->where('image', '!=', 'no_image.png')
                ->pluck('image');
            foreach ($names as $name) {
                if (!$name) continue;
                $f = $dir . DIRECTORY_SEPARATOR . basename($name);
                if (is_file($f)) $bytes += (int) @filesize($f);
            }
        } catch (\Throwable $e) {
            // skip
        }
        return $bytes;
    }

    // ---------------- Panel helper ----------------

    /**
     * Snapshot for the super-admin panel: used/limit/remaining (MB) + percent + human strings.
     * Reads the stored snapshot (recompute() populates it); does not compute live.
     */
    public static function summary(Company $company): array
    {
        $usedMb  = (int) ($company->storage_used_mb ?? 0);
        $limitMb = $company->storageLimitMb();
        $remain  = max(0, $limitMb - $usedMb);
        $pct     = $limitMb > 0 ? min(100, round($usedMb / $limitMb * 100, 1)) : 0;
        return [
            'used_mb'       => $usedMb,
            'limit_mb'      => $limitMb,
            'remaining_mb'  => $remain,
            'percent'       => $pct,
            'used_human'    => self::human($usedMb),
            'limit_human'   => self::human($limitMb),
            'over_limit'    => $usedMb >= $limitMb && $limitMb > 0,
            'calculated_at' => $company->storage_calculated_at,
        ];
    }

    /** MB → human string (MB / GB / TB). */
    public static function human(int $mb): string
    {
        if ($mb >= 1024 * 1024) return round($mb / (1024 * 1024), 2) . ' TB';
        if ($mb >= 1024)        return round($mb / 1024, 2) . ' GB';
        return $mb . ' MB';
    }
}
