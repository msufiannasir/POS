<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Export ONE company's data into a self-contained, data-only SQL seed that a
 * per-site desktop installer loads into its local MariaDB. The schema comes from
 * `php artisan migrate` on the fresh install (always current, includes sync_outbox);
 * this file carries only the rows for company {company}.
 *
 * The seed is written with FOREIGN_KEY_CHECKS=0 so table order never matters, and it
 * includes exactly what an offline install needs to LOG IN (admin user + role +
 * permission pivots + Passport clients) and SELL (full catalog/clients/settings).
 *
 * NOTE: the Passport signing KEY FILES (storage/oauth-private.key / oauth-public.key)
 * must also be shipped with the install — they are not DB rows. The installer build
 * step copies them.
 */
class SiteExport extends Command
{
    protected $signature = 'site:export {company : Company id to export} {--out= : Output .sql path}';
    protected $description = 'Export a single company\'s data as a desktop seed (data-only SQL).';

    /** Tenant tables: dumped WHERE company_id = X. (From the tenant-model audit.) */
    private const SCOPED = [
        'accounts', 'adjustments', 'adjustment_details', 'attendances', 'brands', 'brand_category',
        'categories', 'clients', 'combined_products', 'company_domains', 'company_features',
        'count_stock', 'currencies', 'departments', 'deposits', 'deposit_categories', 'designations',
        'draft_sales', 'draft_sale_details', 'ecommerce_clients', 'email_messages', 'employees',
        'employee_accounts', 'employee_experiences', 'employee_project', 'employee_task',
        'expenses', 'expense_categories', 'holidays', 'impersonation_logs',
        'invoice_number_reservations', 'leaves', 'leave_types', 'office_shifts', 'offline_op_log',
        'payment_purchases', 'payment_purchase_returns', 'payment_sales', 'payment_sale_returns',
        'payment_with_credit_card', 'payrolls', 'pos_settings', 'products', 'product_variants',
        'product_warehouse', 'projects', 'providers', 'purchases', 'purchase_details',
        'purchase_returns', 'purchase_return_details', 'quick_sale_shortcuts', 'quotations',
        'quotation_details', 'sales', 'sale_details', 'sale_returns', 'sale_return_details',
        'settings', 'shipments', 'sms_messages', 'tasks', 'transfers', 'transfer_details',
        'transfer_money', 'units', 'users', 'warehouses',
    ];

    /** Global tables: dumped in full (fixed catalogs / install-wide auth infra).
     *  NOTE: `migrations` is intentionally excluded — the install's own `php artisan
     *  migrate` populates it, so re-importing it would collide. */
    private const GLOBAL_FULL = [
        'permissions', 'oauth_clients', 'oauth_personal_access_clients',
    ];

    public function handle(): int
    {
        $x = (int) $this->argument('company');
        if ($x <= 0) {
            $this->error('Company id must be a positive integer.');
            return self::FAILURE;
        }
        if (!DB::table('companies')->where('id', $x)->exists()) {
            $this->error("Company {$x} not found.");
            return self::FAILURE;
        }

        $out = $this->option('out') ?: storage_path("app/desktop/seeds/site-{$x}.sql");
        @mkdir(dirname($out), 0775, true);

        // Build the per-table plan: table => WHERE clause ('' = whole table).
        $plan = ['companies' => "id = {$x}"];
        foreach (self::SCOPED as $t) {
            $plan[$t] = "company_id = {$x}";
        }
        // roles: company's own + the NULL-company template roles (role resolution needs them).
        $plan['roles'] = "company_id = {$x} OR company_id IS NULL";
        // pivots (no company_id): filter by the company's (or template) roles / users.
        $roleScope = "SELECT id FROM roles WHERE company_id = {$x} OR company_id IS NULL";
        $plan['role_user']       = "role_id IN ({$roleScope})";
        $plan['permission_role'] = "role_id IN ({$roleScope})";
        $plan['user_warehouse']  = "user_id IN (SELECT id FROM users WHERE company_id = {$x})";
        foreach (self::GLOBAL_FULL as $t) {
            $plan[$t] = '';
        }

        $existing = $this->existingTables();
        $pdo = DB::connection()->getPdo();

        $fh = fopen($out, 'w');
        fwrite($fh, "-- Elite POS per-site seed — company {$x}\n");
        fwrite($fh, "-- data-only; schema is created by `php artisan migrate` on the install\n");
        fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

        $totalRows = 0;
        $counts = [];
        foreach ($plan as $table => $where) {
            if (!in_array($table, $existing, true)) {
                continue; // table not in this DB (e.g. sync_outbox on the cloud) — skip
            }
            // Clear any rows the install's `migrate` may have seeded into this table
            // (default company/admin/permissions) BEFORE loading the real company data,
            // so the install ends up with ONLY this company — no stray default accounts.
            fwrite($fh, "\n-- {$table}\nDELETE FROM `{$table}`;\n");
            $rows = $this->dumpTable($fh, $pdo, $table, $where);
            $counts[$table] = $rows;
            $totalRows += $rows;
        }

        fwrite($fh, "\nSET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);

        // Manifest: table=rowcount for every non-empty table, so the installer build can
        // VERIFY the import landed every row (a dropped INSERT chunk is caught, not shipped).
        $manifest = '';
        foreach ($counts as $t => $n) {
            if ($n > 0) { $manifest .= "{$t}={$n}\n"; }
        }
        file_put_contents($out . '.counts', $manifest);

        $mb = round(filesize($out) / 1048576, 2);
        $this->info("Exported company {$x}: " . count($counts) . " tables, {$totalRows} rows -> {$out} ({$mb} MB)");
        return self::SUCCESS;
    }

    private function existingTables(): array
    {
        $db = DB::connection()->getDatabaseName();
        return DB::table('information_schema.tables')
            ->where('table_schema', $db)
            ->pluck('TABLE_NAME', 'table_name')->keys()->map(fn ($t) => (string) $t)->all();
    }

    /** Stream one table's rows as chunked multi-row INSERTs. Returns row count. */
    private function dumpTable($fh, \PDO $pdo, string $table, string $where): int
    {
        $sql = "SELECT * FROM `{$table}`" . ($where !== '' ? " WHERE {$where}" : '');
        $stmt = $pdo->query($sql);

        $count = 0;
        $buffer = [];
        $cols = null;

        $flush = function () use (&$buffer, &$cols, $fh, $table) {
            if (empty($buffer)) {
                return;
            }
            $colList = '`' . implode('`,`', $cols) . '`';
            fwrite($fh, "INSERT INTO `{$table}` ({$colList}) VALUES\n" . implode(",\n", $buffer) . ";\n");
            $buffer = [];
        };

        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            if ($table === 'companies') {
                // Cloud-only: the desktop DB password (encrypted with the CLOUD's APP_KEY) and its
                // version bookkeeping never go into a shop's seed.
                $row = array_filter($row, fn ($k) => !str_starts_with($k, 'desktop_db_password'), ARRAY_FILTER_USE_KEY);
            }
            if ($cols === null) {
                $cols = array_keys($row);
            }
            $vals = [];
            foreach ($row as $v) {
                $vals[] = $v === null ? 'NULL' : $pdo->quote((string) $v);
            }
            $buffer[] = '(' . implode(',', $vals) . ')';
            $count++;
            if (count($buffer) >= 50) {   // small chunks stay well under max_allowed_packet
                $flush();
            }
        }
        $flush();

        return $count;
    }
}
