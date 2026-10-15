<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Allocates a UNIQUE local database port to each company's single-file desktop installer.
 *
 * Why: every single-site desktop app bundles its own MariaDB. If two of them used the same
 * port, launching the second would collide with the first and the app would talk to the WRONG
 * database (the "incorrect login" bug). So each site gets its own port from a pool.
 *
 * Lifecycle (exactly what was asked):
 *   - CREATE a site  -> allocate() assigns the lowest FREE port in the pool and stores it.
 *   - DELETE a site  -> free() clears it, returning the port to the pool.
 *   - NEW site later -> allocate() REUSES the lowest freed port before taking a fresh one.
 *
 * Stored on companies.desktop_db_port (see the 2026_10_12 migration). DB facade queries are
 * used (not Eloquent) so the BelongsToCompany global scope never hides other companies' rows —
 * allocation must see the whole pool.
 */
class PortAllocator
{
    /** Inclusive port pool. 33000+ avoids XAMPP (3306), the legacy desktop port (3309) and 8890. */
    public const POOL_START = 33000;
    public const POOL_END   = 33999;

    /** Return this company's port, allocating one if it doesn't have it yet. */
    public static function forCompany(int $companyId): int
    {
        $existing = (int) DB::table('companies')->where('id', $companyId)->value('desktop_db_port');
        if ($existing >= self::POOL_START && $existing <= self::POOL_END) {
            return $existing;
        }
        return self::allocate($companyId);
    }

    /** Allocate (or keep) a unique port for a company. Reuses the lowest free port in the pool. */
    public static function allocate(int $companyId): int
    {
        return (int) DB::transaction(function () use ($companyId) {
            // Already allocated? keep it (idempotent).
            $current = (int) DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('desktop_db_port');
            if ($current >= self::POOL_START && $current <= self::POOL_END) {
                return $current;
            }

            $taken = DB::table('companies')
                ->whereNotNull('desktop_db_port')
                ->pluck('desktop_db_port')
                ->map(fn ($p) => (int) $p)
                ->flip();

            $port = null;
            for ($p = self::POOL_START; $p <= self::POOL_END; $p++) {
                if (!$taken->has($p)) {
                    $port = $p;
                    break;
                }
            }
            if ($port === null) {
                throw new \RuntimeException('No free desktop DB port available in the pool.');
            }

            DB::table('companies')->where('id', $companyId)->update(['desktop_db_port' => $port]);
            return $port;
        });
    }

    /** Free a company's port back to the pool (call when the site is deleted). Safe if none set. */
    public static function free(int $companyId): void
    {
        DB::table('companies')->where('id', $companyId)->update(['desktop_db_port' => null]);
    }
}
