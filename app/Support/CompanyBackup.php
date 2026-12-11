<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Pure-PHP per-shop database export — works on the cloud (Hostinger DISABLES exec/shell_exec, so
 * the mysqldump-based BackupEngine can't run there). Dumps ONLY the given company's rows across
 * every tenant table (any table that has a `company_id` column) plus the company's own row, as a
 * data-only SQL script that can be re-imported.
 *
 * Two destinations are offered to the super-admin (BackupController@runNow):
 *   - "hosting"  : write the .sql to storage/app/backups/ on the server (re-downloadable later).
 *   - "local"    : stream the .sql straight to the admin's computer (nothing kept on the server).
 *
 * Scope note: this is a DATABASE backup (records). Uploaded files (product images, proofs) live
 * separately on disk and are not bundled here.
 */
class CompanyBackup
{
    /** Build the full SQL dump (string) for one company. */
    public static function sql(int $companyId): string
    {
        $pdo    = DB::connection()->getPdo();
        $dbName = DB::connection()->getDatabaseName();

        $out  = "-- Techsols POS — per-shop backup\n";
        $out .= "-- Company #{$companyId} · generated " . now()->toDateTimeString() . "\n";
        $out .= "SET NAMES utf8mb4;\n";
        $out .= "SET FOREIGN_KEY_CHECKS=0;\n";

        // The company's own row first (the `companies` table has no company_id column).
        $out .= self::dumpRows($pdo, 'companies', DB::select('SELECT * FROM `companies` WHERE id = ?', [$companyId]));

        // Every tenant table, scoped to this company. Discovered dynamically so new tables are
        // picked up automatically and a missing one can never break the dump.
        $tables = DB::select(
            "SELECT TABLE_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND COLUMN_NAME = 'company_id' ORDER BY TABLE_NAME",
            [$dbName]
        );
        foreach ($tables as $t) {
            $table = $t->TABLE_NAME;
            try {
                $rows = DB::select("SELECT * FROM `{$table}` WHERE company_id = ?", [$companyId]);
                $out .= self::dumpRows($pdo, $table, $rows);
            } catch (\Throwable $e) {
                $out .= "\n-- {$table}: skipped ({$e->getMessage()})\n";
            }
        }

        $out .= "\nSET FOREIGN_KEY_CHECKS=1;\n";
        return $out;
    }

    /** Write the dump to storage/app/backups and return [path, filename, size_mb]. */
    public static function toFile(int $companyId): array
    {
        $dir = storage_path('app/backups');
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $name = 'company-' . $companyId . '-' . now()->format('Y-m-d_His') . '.sql';
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, self::sql($companyId));
        return [
            'path'     => $path,
            'filename' => $name,
            'size_mb'  => max(1, (int) ceil(((int) @filesize($path)) / (1024 * 1024))),
        ];
    }

    /** Render one table's rows as INSERT statements (data-only). */
    private static function dumpRows(\PDO $pdo, string $table, array $rows): string
    {
        if (empty($rows)) return '';
        $sql  = "\n-- {$table} (" . count($rows) . " rows)\n";
        $cols = array_keys((array) $rows[0]);
        $colList = '`' . implode('`,`', $cols) . '`';
        foreach ($rows as $row) {
            $vals = array_map(function ($v) use ($pdo) {
                if ($v === null)                return 'NULL';
                if (is_int($v) || is_float($v)) return (string) $v;
                if (is_bool($v))                return $v ? '1' : '0';
                return $pdo->quote((string) $v);
            }, array_values((array) $row));
            $sql .= "INSERT INTO `{$table}` ({$colList}) VALUES (" . implode(',', $vals) . ");\n";
        }
        return $sql;
    }
}
