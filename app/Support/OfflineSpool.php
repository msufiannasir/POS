<?php

namespace App\Support;

/**
 * Server-side offline SPOOL — a durable, DB-independent safety net.
 *
 * Purpose: a completed sale/purchase must NEVER be lost because MySQL was down.
 * When the web server is up but the database is unreachable, the browser posts each
 * completed transaction to the PUBLIC /api/pos/offline_spool endpoint, which appends it
 * to a file here (one JSON object per line — JSONL). No database is touched on write.
 *
 * Trust without a database: the browser attaches a TICKET that was minted while it was
 * ONLINE (see /api/pos/offline_ticket). The ticket is an APP_KEY-HMAC over
 * {company_id, user_id, exp}, so this class can verify WHO the data belongs to using only
 * config('app.key') — never the DB. The company/user are taken from the SIGNED ticket,
 * not from client-supplied fields, so a caller cannot spool into another tenant.
 *
 * Replay: `php artisan offline:replay` reads these files once the DB is back and pushes
 * every entry through the existing idempotent sync path (UNIQUE(company_id, client_uuid)),
 * so replaying twice can never create a duplicate. Synced entries are removed; failures
 * are kept for the next run.
 */
class OfflineSpool
{
    /** Ticket lifetime — must comfortably cover the app's offline window. */
    const TTL_DAYS = 90;

    /** Guards against a single oversized entry / runaway file (DoS on a public route). */
    const MAX_ENTRY_BYTES = 262144;      // 256 KB per transaction
    const MAX_FILE_BYTES  = 52428800;    // 50 MB per company spool

    public static function dir(): string
    {
        $d = storage_path('app' . DIRECTORY_SEPARATOR . 'offline_spool');
        if (!is_dir($d)) {
            @mkdir($d, 0775, true);
        }
        return $d;
    }

    protected static function key(): string
    {
        return (string) config('app.key');
    }

    // ---- Ticket (sign while online, verify later with NO database) --------------------

    public static function issueTicket($companyId, $userId, $ttlDays = self::TTL_DAYS): string
    {
        $payload = [
            'c'   => (int) $companyId,
            'u'   => (int) $userId,
            'exp' => time() + ($ttlDays * 86400),
        ];
        $b   = self::b64url(json_encode($payload));
        $sig = hash_hmac('sha256', $b, self::key());
        return $b . '.' . $sig;
    }

    /** @return array{company_id:int,user_id:int}|null */
    public static function verifyTicket($ticket)
    {
        if (!is_string($ticket) || strpos($ticket, '.') === false) {
            return null;
        }
        [$b, $sig] = explode('.', $ticket, 2);
        $expected = hash_hmac('sha256', $b, self::key());
        if (!hash_equals($expected, (string) $sig)) {
            return null;
        }
        $payload = json_decode(self::b64urlDecode($b), true);
        if (!is_array($payload) || empty($payload['c'])) {
            return null;
        }
        if (!isset($payload['exp']) || $payload['exp'] < time()) {
            return null; // expired
        }
        return ['company_id' => (int) $payload['c'], 'user_id' => (int) ($payload['u'] ?? 0)];
    }

    // ---- Durable write (no DB) --------------------------------------------------------

    public static function file($companyId): string
    {
        return self::dir() . DIRECTORY_SEPARATOR . 'company_' . (int) $companyId . '.jsonl';
    }

    /** Append one completed transaction. Returns false if a guard rejects it. */
    public static function append($companyId, $userId, $type, array $payload): bool
    {
        $entry = [
            'received_at' => gmdate('c'),
            'company_id'  => (int) $companyId,
            'user_id'     => (int) $userId,
            'type'        => $type === 'purchase' ? 'purchase' : 'sale',
            'client_uuid' => isset($payload['client_uuid']) ? (string) $payload['client_uuid'] : null,
            'payload'     => $payload,
        ];
        $line = json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n";
        if (strlen($line) > self::MAX_ENTRY_BYTES) {
            return false;
        }
        $f = self::file($companyId);
        if (is_file($f) && filesize($f) > self::MAX_FILE_BYTES) {
            return false;
        }
        return file_put_contents($f, $line, FILE_APPEND | LOCK_EX) !== false;
    }

    // ---- Read / rewrite (used by the replay command) ----------------------------------

    /** @return string[] absolute paths of all per-company spool files */
    public static function files(): array
    {
        return glob(self::dir() . DIRECTORY_SEPARATOR . 'company_*.jsonl') ?: [];
    }

    public static function hasPending(): bool
    {
        foreach (self::files() as $f) {
            if (@filesize($f) > 0) {
                return true;
            }
        }
        return false;
    }

    public static function companyIdFromFile($file): int
    {
        return (int) preg_replace('/\D/', '', basename($file));
    }

    /** @return array<int,array> parsed entries (bad lines skipped) */
    public static function read($file): array
    {
        $out = [];
        $fh  = @fopen($file, 'r');
        if (!$fh) {
            return $out;
        }
        while (($l = fgets($fh)) !== false) {
            $l = trim($l);
            if ($l === '') {
                continue;
            }
            $e = json_decode($l, true);
            if (is_array($e)) {
                $out[] = $e;
            }
        }
        fclose($fh);
        return $out;
    }

    /** Rewrite a spool file with only the entries still awaiting sync (delete if none). */
    public static function rewrite($file, array $keptEntries): void
    {
        if (empty($keptEntries)) {
            @unlink($file);
            return;
        }
        $buf = '';
        foreach ($keptEntries as $e) {
            $buf .= json_encode($e, JSON_UNESCAPED_UNICODE) . "\n";
        }
        $tmp = $file . '.tmp';
        file_put_contents($tmp, $buf, LOCK_EX);
        @rename($tmp, $file);
    }

    protected static function b64url($s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    protected static function b64urlDecode($s): string
    {
        return base64_decode(strtr($s, '-_', '+/'));
    }
}
