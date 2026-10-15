<?php

namespace App\Support;

/**
 * Fast, cached database-reachability check — DB-independent by design.
 *
 * When MySQL is STOPPED (not just refused), a PDO/connect on Windows can hang ~10-20s
 * because the port is *filtered* and the connect timeout is not honoured. That would make
 * every request that touches the DB (tenant/domain/feature middleware) crawl. This helper
 * probes the DB's TCP port with a short-timeout socket (which IS honoured) and caches the
 * up/down result in a tiny file for a few seconds, so at most one request per window pays
 * the probe cost and the rest short-circuit instantly.
 */
class DbHealth
{
    /** How long a probe result is trusted before re-checking. */
    const TTL_SECONDS = 3;
    const PROBE_TIMEOUT = 1.5;

    private static $memo = null; // per-request memo

    public static function isUp(): bool
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        $cacheFile = self::cacheFile();
        $now = time();

        // Fresh cached verdict?
        if (is_file($cacheFile)) {
            $c = @json_decode(@file_get_contents($cacheFile), true);
            if (is_array($c) && isset($c['at'], $c['up']) && ($now - (int) $c['at']) < self::TTL_SECONDS) {
                return self::$memo = (bool) $c['up'];
            }
        }

        $up = self::probe();
        @file_put_contents($cacheFile, json_encode(['up' => $up, 'at' => $now]), LOCK_EX);
        return self::$memo = $up;
    }

    /** True TCP probe of the configured DB host:port. */
    private static function probe(): bool
    {
        try {
            $conn = config('database.connections.' . config('database.default'));
            $host = $conn['host'] ?? '127.0.0.1';
            $port = (int) ($conn['port'] ?? 3306);
            $fp = @fsockopen($host, $port, $errno, $errstr, self::PROBE_TIMEOUT);
            if (!$fp) {
                return false;
            }
            fclose($fp);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function cacheFile(): string
    {
        return storage_path('framework' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'db_health.json');
    }

    /** Let the ping endpoint reuse the probe + refresh the shared cache. */
    public static function forget(): void
    {
        self::$memo = null;
        @unlink(self::cacheFile());
    }
}
