<?php

namespace App\Console\Commands;

use App\Models\SyncOutbox;
use App\Support\SyncToken;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Push locally-captured operations from a DESKTOP install up to the cloud.
 *
 * Reuses the existing offline-replay endpoints the browser-offline mode uses:
 *   - sales → POST {sales:[...]} /api/pos/offline_sync   (dedup on sales.client_uuid)
 *   - rest  → POST {ops:[...]}   /api/offline/sync_ops    (dedup on offline_op_log)
 *
 * Idempotent and crash-safe: each row carries a stable client_uuid, so re-pushing
 * after a lost acknowledgement (or after being offline for weeks) is returned as
 * `duplicate` by the cloud and never double-applied.
 */
class SyncPush extends Command
{
    protected $signature = 'sync:push {--limit=0 : Max rows to push this run (0 = config batch)}';
    protected $description = 'Push queued offline operations up to the cloud (desktop installs only).';

    public function handle(): int
    {
        if (config('sync.role') !== 'desktop') {
            $this->warn('sync:push only runs on desktop installs (SYNC_ROLE=desktop). Nothing to do.');
            return self::SUCCESS;
        }

        $base  = rtrim((string) config('sync.base_url'), '/');
        $token = (string) config('sync.token');
        if ($base === '' || $token === '') {
            $this->error('CLOUD_SYNC_BASE_URL and CLOUD_SYNC_TOKEN must be configured.');
            return self::FAILURE;
        }

        // STRONG SYNC — DB-ready guard. The outbox AND token-health both read the LOCAL database,
        // and on desktop the bundled DB can be momentarily down (just restarted / still booting).
        // Ensure it's up and reachable BEFORE we query it — otherwise a PDO connection error would
        // CRASH the run (the exact failure seen in the field). If it can't be reached, exit QUIETLY
        // and retry next run — never fail, never lose the queued backlog.
        if (!$this->ensureLocalDbReady()) {
            $this->warn('Local database not reachable yet — will retry next run (backlog preserved).');
            return self::SUCCESS;
        }

        // Guard: if the token belongs to the WRONG site (crossed/stranded token), every push
        // would be rejected by the cloud ("product does not belong to your company") and the
        // rows would burn through their retry budget and die as `failed`. Halt BEFORE sending so
        // the backlog stays `pending` and recovers automatically once the token is corrected.
        try {
            $health = SyncToken::health();
        } catch (\Throwable $e) {
            $this->warn('Could not read token health (DB busy) — will retry next run.');
            return self::SUCCESS;
        }
        if (!$health['ok']) {
            $this->error('Sync halted — ' . $health['reason']);
            $this->warn('Run `php artisan sync:verify-token` for details. Nothing was pushed; the backlog is preserved.');
            return self::SUCCESS;
        }
        // Token healthy → revive any rows that died under a previous wrong token.
        SyncToken::reviveCrossedTokenFailures();

        // Cheap connectivity probe. If the cloud is unreachable we exit quietly — the
        // outbox just keeps queuing, however long the shop stays offline.
        try {
            $ping = Http::withOptions(['verify' => \App\Support\CloudCa::verify()])->timeout(6)->get($base . '/api/ping');
            if (!$ping->successful()) {
                $this->warn('Cloud not reachable (ping HTTP ' . $ping->status() . ') — will retry later.');
                return self::SUCCESS;
            }
        } catch (\Throwable $e) {
            $this->warn('Cloud offline — will retry later. (' . $e->getMessage() . ')');
            return self::SUCCESS;
        }

        $max   = (int) config('sync.max_attempts', 10);
        $limit = (int) $this->option('limit');
        if ($limit <= 0) {
            $limit = (int) config('sync.batch', 100);
        }

        $pending = SyncOutbox::whereIn('status', ['pending', 'error'])
            ->where('attempts', '<', $max)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($pending->isEmpty()) {
            $this->info('Nothing to sync.');
            return self::SUCCESS;
        }

        $tally = ['created' => 0, 'duplicate' => 0, 'retry' => 0, 'failed' => 0, 'skipped' => 0];

        // TWO PASSES so a doc created AND edited/deleted while fully offline still syncs: push
        // all CREATES first (which stamps each create row's remote_id = its cloud id), THEN push
        // the edit/delete ops — resolving each one's cloud target from its create's now-known
        // remote_id. Without this, an edit/delete captured before its create ever synced had no
        // cloud id to point at and was dropped.
        //
        // PASS 1 — creates, in CHRONOLOGICAL (outbox-id) order. ORDER MATTERS FOR STOCK: a sale
        // deducts stock the shop had ADDED (add_stock) or received (purchase) just before it; if
        // the sale is replayed on the cloud BEFORE that stock-adding op, the cloud's oversell floor
        // (max(0, qte - qty)) finds no stock and the sale's deduction is silently lost — leaving
        // the cloud 5-too-high (e.g. shop: +10, sell 5 → local 15; cloud replayed sale-first →
        // floored then +10 → 20). Replaying in the exact order the ops happened on the device fixes
        // this, and also keeps a sale before its payment (a payment is always created after its
        // sale), so no special-casing is needed. Sale creates ride the POS endpoint; others go via
        // sync_ops — so we walk consecutive same-endpoint runs and push each as a batch, in order.
        $creates = $pending->filter(fn ($r) => $r->op === 'create')->sortBy('id')->values();
        $mods    = $pending->filter(fn ($r) => $r->op !== 'create')->values();  // update/delete

        $i = 0;
        $count = $creates->count();
        while ($i < $count) {
            $isSale = $creates[$i]->entity === 'sale';
            $run = [];
            while ($i < $count && (($creates[$i]->entity === 'sale') === $isSale)) {
                $run[] = $creates[$i];
                $i++;
            }
            $runRows = collect($run)->values();
            if ($isSale) {
                $this->pushBatch(
                    $base . '/api/pos/offline_sync', $token, $runRows,
                    fn ($row) => array_merge((array) $row->payload, ['client_uuid' => $row->client_uuid]),
                    'sales', 'server_id', 'Ref', $tally, $max
                );
            } else {
                $this->pushBatch(
                    $base . '/api/offline/sync_ops', $token, $runRows,
                    fn ($row) => ['client_uuid' => $row->client_uuid, 'entity' => $row->entity, 'op' => $row->op, 'payload' => (array) $row->payload],
                    'ops', 'target_id', null, $tally, $max
                );
            }
        }

        // PASS 2 — edits/deletes. For a TRANSACTION mod, the cloud target is its create's
        // remote_id (re-read now, after Pass 1). Master-data mods resolve by natural key on the
        // cloud (sync_ops) and need no target_id. A transaction mod whose create still has no
        // remote_id (create not yet accepted) is left pending for a later run.
        if ($mods->isNotEmpty()) {
            $sendable = $mods->filter(function ($row) {
                if ($this->masterEntity($row->entity)) {
                    return true; // resolved by code/name upstream
                }
                $payload = (array) $row->payload;
                if (!empty($payload['target_id'])) {
                    return true; // target already known (create synced in a prior run)
                }
                $remote = SyncOutbox::where('entity', $row->entity)->where('op', 'create')
                    ->where('local_id', $row->local_id)->whereNotNull('remote_id')->value('remote_id');
                if ($remote) {
                    $row->payload = array_merge($payload, ['target_id' => $remote]); // persist resolved target
                    $row->save();
                    return true;
                }
                return false; // create not on the cloud yet — retry next run
            })->values();

            if ($sendable->isNotEmpty()) {
                $this->pushBatch(
                    $base . '/api/offline/sync_ops', $token, $sendable,
                    fn ($row) => ['client_uuid' => $row->client_uuid, 'entity' => $row->entity, 'op' => $row->op, 'payload' => (array) $row->payload],
                    'ops', 'target_id', null, $tally, $max
                );
            }
            $waiting = $mods->count() - $sendable->count();
            if ($waiting > 0) {
                $this->warn("{$waiting} edit/delete op(s) waiting for their create to sync first — will retry.");
            }
        }

        $this->info("Sync complete: {$tally['created']} created, {$tally['duplicate']} duplicate, {$tally['retry']} will-retry, {$tally['failed']} failed, " . ($tally['skipped'] ?? 0) . " skipped.");
        return self::SUCCESS;
    }

    /**
     * STRONG SYNC: ensure the LOCAL database is up + accepting connections before we query it.
     * On desktop, start the bundled DB if it's down (self-heal), then poll up to ~6s. Returns
     * false if still unreachable (caller exits gracefully + retries) so a momentarily-down DB
     * NEVER crashes the sync with a PDO connection error and NEVER loses the queued backlog.
     */
    private function ensureLocalDbReady(): bool
    {
        try { \App\Support\DesktopDb::ensureStarted(); } catch (\Throwable $e) { /* best effort */ }
        for ($i = 0; $i < 12; $i++) {
            try {
                \DB::connection()->select('select 1');
                return true;
            } catch (\Throwable $e) {
                try { \DB::disconnect(); } catch (\Throwable $x) { /* drop broken handle */ }
                usleep(500000); // 0.5s between tries (~6s total) — the DB may still be booting
            }
        }
        return false;
    }

    /** Master-data entities resolve edit/delete targets by natural key upstream (not remote_id). */
    private function masterEntity(string $entity): bool
    {
        return \App\Support\ProductResolver::masterKey($entity) !== null;
    }

    /**
     * POST one batch and reconcile the per-op results back onto the outbox rows.
     *
     * @param  callable $build     maps a SyncOutbox row → the element to send
     * @param  string   $wrapKey   request wrapper key ('sales' or 'ops')
     * @param  string   $idKey     result field holding the cloud's new id
     * @param  ?string  $refKey    result field holding the cloud's Ref (null for sync_ops)
     */
    private function pushBatch(string $url, string $token, $rows, callable $build, string $wrapKey, string $idKey, ?string $refKey, array &$tally, int $max): void
    {
        $items = $rows->map($build)->all();

        try {
            $res = Http::withOptions(['verify' => \App\Support\CloudCa::verify()])->withToken($token)->acceptJson()->timeout(60)->post($url, [$wrapKey => $items]);
        } catch (\Throwable $e) {
            // No response at all = the shop lost internet mid-push. Infrastructure, not a bad op:
            // keep the rows pending and retry — never let a blip light the red "Sync error" badge.
            foreach ($rows as $row) { $this->softRetry($row, 'Cloud unreachable: ' . $e->getMessage(), $tally); }
            return;
        }

        if (!$res->successful()) {
            // Whole-batch HTTP failure (5xx / auth / gateway) is also infrastructure, not a per-op
            // rejection — keep pending and retry rather than marking every queued sale failed.
            $msg = 'HTTP ' . $res->status() . ' ' . substr((string) $res->body(), 0, 200);
            foreach ($rows as $row) { $this->softRetry($row, $msg, $tally); }
            return;
        }

        // Index results by client_uuid so order/count mismatches don't matter.
        $byUuid = [];
        foreach ((array) $res->json('results') as $r) {
            if (isset($r['client_uuid'])) {
                $byUuid[$r['client_uuid']] = $r;
            }
        }

        foreach ($rows as $row) {
            $r = $byUuid[$row->client_uuid] ?? null;
            if (!$r) {
                $this->bumpRetry($row, 'Cloud returned no result for this op', $tally, $max);
                continue;
            }
            $status = $r['status'] ?? 'error';

            if ($status === 'created' || $status === 'duplicate') {
                $row->update([
                    'status'     => 'synced',
                    'synced_at'  => now(),
                    'remote_id'  => $r[$idKey] ?? null,
                    'remote_ref' => $refKey ? ($r[$refKey] ?? null) : null,
                    'last_error' => null,
                ]);
                $tally[$status === 'created' ? 'created' : 'duplicate']++;
            } elseif ($status === 'rejected') {
                // The cloud will never accept this op (e.g. a duplicate it can't match, or a line it
                // can't resolve). This is a benign DROPPED op, NOT a broken sync — mark it 'skipped'
                // (terminal, not retried) so it does NOT raise the alarming red "Sync error" badge;
                // the shop surfaces it as a calm "N change(s) skipped" message instead.
                $row->update(['status' => 'skipped', 'last_error' => $r['message'] ?? 'skipped by cloud']);
                $tally['skipped'] = ($tally['skipped'] ?? 0) + 1;
            } else {
                // Transient error — keep it pending and try again next run.
                $this->bumpRetry($row, $r['message'] ?? 'transient error', $tally, $max);
            }
        }
    }

    /**
     * A whole-batch failure (no response / HTTP 5xx / auth) is INFRASTRUCTURE, not a bad op:
     * keep the row pending (status 'error' still counts as pending in the UI) and retry on the
     * next run WITHOUT counting toward the failure cap. This guarantees a connectivity blip or a
     * momentarily-down cloud can never land a queued sale in `failed` — i.e. never shows the red
     * "Sync error" badge; it stays a calm "Pending" until the cloud is reachable again.
     */
    private function softRetry($row, $message, array &$tally): void
    {
        $row->update(['status' => 'error', 'last_error' => substr((string) $message, 0, 1000)]);
        $tally['retry']++;
    }

    private function bumpRetry($row, $message, array &$tally, int $max): void
    {
        $attempts = (int) $row->attempts + 1;
        $dead = $attempts >= $max;
        $row->update([
            'status'     => $dead ? 'failed' : 'error',
            'attempts'   => $attempts,
            'last_error' => substr((string) $message, 0, 1000),
        ]);
        $tally[$dead ? 'failed' : 'retry']++;
    }
}
