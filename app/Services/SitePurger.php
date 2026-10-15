<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Permanently purge a company and ALL of its data from the database — the irreversible
 * counterpart to the normal (soft) delete. Engineered to be safe by default:
 *
 *   1. Guards: company must exist, can never be id=1 (Default Company), and can never be the
 *      actor's own active company.
 *   2. Mandatory backup FIRST (fail-closed): a full single-company snapshot is written to
 *      deploy/backups/ via `site:export`. No backup file => the purge aborts; nothing deleted.
 *   3. Single transaction: every `company_id` table is discovered from information_schema
 *      (so no table — e.g. sync_outbox or any future one — can be silently missed), plus the
 *      company's Passport tokens and the companies row itself, are deleted all-or-nothing.
 *      FOREIGN_KEY_CHECKS is disabled only for the duration and always re-enabled.
 *   4. An audit row (who/when/what, per-table counts, backup path) is written inside the txn.
 *   5. On-disk per-company files are removed AFTER commit (filesystem deletes can't roll back).
 *
 * The caller (controller / CLI) is responsible for super-admin auth and the typed-name
 * confirmation; this service re-checks the structural guards as defence in depth.
 */
class SitePurger
{
    /** Never purge the platform's Default Company. */
    public const PROTECTED_COMPANY_ID = 1;

    /**
     * Child-first ordering hint (line-items → transactions → masters). With FOREIGN_KEY_CHECKS
     * off the order is not required for correctness, but deleting children first keeps the
     * operation clean and the counts readable. Any company_id table NOT listed here is still
     * purged (appended after these), so the set is always complete.
     */
    private const ORDER_HINT = [
        'sale_details', 'sale_return_details', 'purchase_details', 'purchase_return_details',
        'quotation_details', 'transfer_details', 'adjustment_details', 'draft_sale_details',
        'payment_sales', 'payment_sale_returns', 'payment_purchases', 'payment_purchase_returns',
        'payment_with_credit_card', 'shipments',
        'sales', 'sale_returns', 'purchases', 'purchase_returns', 'quotations', 'transfers',
        'adjustments', 'draft_sales', 'count_stock', 'transfer_money', 'deposits', 'expenses',
        'offline_op_log', 'sync_outbox', 'invoice_number_reservations', 'impersonation_logs',
        'attendances', 'leaves', 'payrolls', 'employee_task', 'employee_project',
        'employee_experiences', 'employee_accounts', 'tasks', 'projects', 'employees',
        'designations', 'departments', 'office_shifts', 'holidays', 'leave_types',
        'product_warehouse', 'product_variants', 'combined_products', 'products',
        'brand_category', 'brands', 'categories', 'units', 'providers', 'clients',
        'ecommerce_clients', 'accounts', 'deposit_categories', 'expense_categories',
        'pos_settings', 'settings', 'currencies', 'quick_sale_shortcuts',
        'email_messages', 'sms_messages', 'company_features', 'company_domains',
        'roles', 'users',
    ];

    /**
     * @return array{company_id:int,company_name:string,backup_path:string,total_rows:int,row_counts:array<string,int>,purged_at:string}
     * @throws \RuntimeException on any guard failure or if the backup cannot be written.
     */
    public function purge(int $companyId, ?int $actorUserId = null, ?int $actorCompanyId = null, ?string $actorName = null): array
    {
        $company = DB::table('companies')->where('id', $companyId)->first();
        if (!$company) {
            throw new \RuntimeException("Company {$companyId} does not exist.");
        }
        if ($companyId === self::PROTECTED_COMPANY_ID) {
            throw new \RuntimeException('The Default Company (id 1) can never be purged.');
        }
        if ($actorCompanyId !== null && $companyId === $actorCompanyId) {
            throw new \RuntimeException('You cannot purge the company you are currently operating as.');
        }

        // 1) Mandatory backup FIRST — fail closed.
        $backupPath = $this->backup($companyId, $company->slug ?? null);

        // 2) Collect the company's user ids up-front (needed to clear Passport tokens that
        //    carry no company_id), before the users rows are deleted.
        $userIds = DB::table('users')->where('company_id', $companyId)->pluck('id')->all();

        // 3) Build the complete, de-duplicated delete list from the live schema.
        $tables = $this->companyScopedTables();        // every table with a company_id column
        $ordered = array_values(array_unique(array_merge(
            array_values(array_intersect(self::ORDER_HINT, $tables)),  // known order first
            array_values(array_diff($tables, self::ORDER_HINT))        // anything else, appended
        )));

        $counts = [];
        DB::transaction(function () use ($companyId, $company, $ordered, $userIds, $actorUserId, $actorName, $backupPath, &$counts) {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            try {
                // Passport tokens (no company_id — scoped by the company's user ids).
                if (!empty($userIds)) {
                    if (Schema::hasTable('oauth_access_tokens')) {
                        if (Schema::hasTable('oauth_refresh_tokens')) {
                            $atIds = DB::table('oauth_access_tokens')->whereIn('user_id', $userIds)->pluck('id')->all();
                            if (!empty($atIds)) {
                                $counts['oauth_refresh_tokens'] = DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $atIds)->delete();
                            }
                        }
                        $counts['oauth_access_tokens'] = DB::table('oauth_access_tokens')->whereIn('user_id', $userIds)->delete();
                    }
                    if (Schema::hasTable('oauth_auth_codes')) {
                        $counts['oauth_auth_codes'] = DB::table('oauth_auth_codes')->whereIn('user_id', $userIds)->delete();
                    }
                }

                // Every company_id table.
                foreach ($ordered as $table) {
                    $counts[$table] = DB::table($table)->where('company_id', $companyId)->delete();
                }

                // The parent row itself (companies has no company_id — delete by id, last).
                $counts['companies'] = DB::table('companies')->where('id', $companyId)->delete();

                // 4) Audit (inside the txn so it rolls back with the deletes on any failure).
                $total = array_sum($counts);
                DB::table('purge_audit')->insert([
                    'company_id'    => $companyId,
                    'company_name'  => (string) ($company->name ?? ('company ' . $companyId)),
                    'actor_user_id' => $actorUserId,
                    'actor_name'    => $actorName,
                    'total_rows'    => $total,
                    'row_counts'    => json_encode($counts),
                    'backup_path'   => $backupPath,
                    'purged_at'     => now(),
                ]);
            } finally {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        });

        // 5) Best-effort on-disk cleanup AFTER commit (cannot be rolled back, so do it last).
        $this->deleteCompanyFiles($companyId);

        $result = [
            'company_id'   => $companyId,
            'company_name' => (string) ($company->name ?? ('company ' . $companyId)),
            'backup_path'  => $backupPath,
            'total_rows'   => array_sum($counts),
            'row_counts'   => $counts,
            'purged_at'    => now()->toIso8601String(),
        ];
        Log::warning('Site purged (permanent)', $result + ['actor_user_id' => $actorUserId]);

        return $result;
    }

    /**
     * Every table in the current database that carries a company_id column — EXCEPT the
     * purge audit trail itself (it records purges; it is never tenant data and must survive
     * so the history of a purge is not erased by that same purge).
     */
    public const NON_TENANT_TABLES = ['purge_audit'];

    public function companyScopedTables(): array
    {
        $db = DB::getDatabaseName();
        return DB::table('information_schema.columns')
            ->where('table_schema', $db)
            ->where('column_name', 'company_id')
            ->whereNotIn('table_name', self::NON_TENANT_TABLES)
            ->orderBy('table_name')
            ->pluck('table_name')
            ->map(fn ($t) => (string) $t)
            ->all();
    }

    /** Write the mandatory pre-purge snapshot; throws (aborting the purge) if it fails. */
    private function backup(int $companyId, ?string $slug): string
    {
        $slug = preg_replace('/[^a-z0-9\-]/i', '', (string) ($slug ?? '')) ?: ('site' . $companyId);
        $dir = base_path('deploy/backups');
        @mkdir($dir, 0775, true);
        $path = $dir . '/purge_' . $slug . '_' . now()->format('Ymd_His') . '.sql';

        try {
            Artisan::call('site:export', ['company' => $companyId, '--out' => $path]);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Pre-purge backup failed (export error) — purge aborted: ' . $e->getMessage());
        }

        if (!is_file($path) || filesize($path) < 100) {
            throw new \RuntimeException('Pre-purge backup was not written or is empty — purge aborted (fail-closed).');
        }

        return $path;
    }

    /** Remove known per-company files/dirs. Best-effort; never throws (purge already committed). */
    private function deleteCompanyFiles(int $companyId): void
    {
        $targets = [
            storage_path("app/desktop/sites/{$companyId}"),  // desktop installer downloads
            storage_path("app/company/{$companyId}"),        // any per-company uploads
        ];
        foreach ($targets as $dir) {
            try {
                if (is_dir($dir)) {
                    $this->rrmdir($dir);
                }
            } catch (\Throwable $e) {
                Log::warning("Purge: could not remove {$dir}: " . $e->getMessage());
            }
        }
    }

    private function rrmdir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $f;
            is_dir($p) ? $this->rrmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
