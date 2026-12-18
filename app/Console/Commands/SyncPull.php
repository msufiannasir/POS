<?php

namespace App\Console\Commands;

use App\Support\DesktopDbAuth;
use App\Support\OfflineEntities;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Pull the shop's MASTER data down from the cloud into the local desktop DB.
 *
 * Applies new/changed catalog + reference rows (products, prices, categories, brands,
 * units, clients, suppliers, warehouses, accounts, currencies) by primary-key upsert,
 * so ids stay aligned with the cloud (the desktop was seeded from it).
 *
 * STOCK IS TREATED AS INSERT-ONLY: a brand-new product's stock row is created so it is
 * immediately sellable, but an existing product's local quantity is NEVER overwritten —
 * local stock reflects the shop's own offline sales and is authoritative on the device.
 *
 * Transactions (sales/purchases/payments) are never pulled; those only flow UP (sync:push).
 */
class SyncPull extends Command
{
    protected $signature = 'sync:pull';
    protected $description = 'Pull master data (catalog, clients, ...) down from the cloud (desktop installs only).';

    /** Response key => local table name, in FK-safe apply order (parents before children). */
    private const TABLES = [
        'warehouses'         => 'warehouses',
        'categories'         => 'categories',
        'brands'             => 'brands',
        'units'              => 'units',
        'currencies'         => 'currencies',
        'accounts'           => 'accounts',
        'expense_categories' => 'expense_categories',
        'suppliers'          => 'providers',
        'clients'            => 'clients',
        'products'           => 'products',
        'product_variants'   => 'product_variants',
    ];

    /** Master tables created-offline-capable: reconcile a round-tripped row by this natural key. */
    private const DEDUP_KEYS = [
        'clients'    => 'code',
        'providers'  => 'code',
        'categories' => 'code',
        'brands'     => 'name',
        'units'      => 'name',
    ];

    /** Tables whose soft-deletes propagate down from the cloud, matched by this natural key. */
    private const DELETE_KEYS = [
        'products'   => 'code',
        'clients'    => 'code',
        'providers'  => 'code',
        'categories' => 'code',
        'brands'     => 'name',
        'units'      => 'name',
    ];

    public function handle(): int
    {
        if (config('sync.role') !== 'desktop') {
            $this->warn('sync:pull only runs on desktop installs (SYNC_ROLE=desktop). Nothing to do.');
            return self::SUCCESS;
        }

        $base  = rtrim((string) config('sync.base_url'), '/');
        $token = (string) config('sync.token');
        if ($base === '' || $token === '') {
            $this->error('CLOUD_SYNC_BASE_URL and CLOUD_SYNC_TOKEN must be configured.');
            return self::FAILURE;
        }

        try {
            $res = Http::withOptions(['verify' => \App\Support\CloudCa::verify()])->withToken($token)->acceptJson()->timeout(120)
                ->withHeaders(['X-Desktop-Db-Version' => (string) DesktopDbAuth::appliedVersion()])
                ->get($base . '/api/sync/pull');
        } catch (\Throwable $e) {
            $this->warn('Cloud offline — will retry later. (' . $e->getMessage() . ')');
            return self::SUCCESS;
        }
        if (!$res->successful()) {
            $this->warn('Cloud pull failed (HTTP ' . $res->status() . ') — will retry later.');
            return self::SUCCESS;
        }

        $data = (array) $res->json();
        $applied = [];
        $productIdRemap = [];   // cloud product id => local id, for desktop-origin round-trips

        foreach (self::TABLES as $key => $table) {
            $rows = $data[$key] ?? [];
            if (empty($rows)) {
                continue;
            }
            try {
                if ($table === 'products') {
                    // Reconcile by (company_id, code) so a product that originated on THIS
                    // desktop and round-tripped via the cloud updates the existing local row
                    // instead of inserting a duplicate (which would hit the unique code index).
                    [$n, $productIdRemap] = $this->applyProducts($rows);
                    $applied[$table] = $n;
                    continue;
                }
                // Other master data created on THIS desktop also round-trips with a different
                // cloud id — reconcile by its natural key (code/name) so it updates in place
                // instead of inserting a duplicate. Cloud-authored rows still upsert by id.
                if (isset(self::DEDUP_KEYS[$table])) {
                    $applied[$table] = $this->applyByKey($table, $rows, self::DEDUP_KEYS[$table]);
                    continue;
                }
                $n = 0;
                foreach (array_chunk($rows, 200) as $chunk) {
                    $cols   = array_keys($chunk[0]);
                    $update = array_values(array_diff($cols, ['id']));   // update everything but the PK
                    DB::table($table)->upsert($chunk, ['id'], $update);
                    $n += count($chunk);
                }
                $applied[$table] = $n;
            } catch (\Throwable $e) {
                $this->warn("  {$table}: skipped (" . $e->getMessage() . ')');
            }
        }

        // Stock: INSERT-only (never clobber a local quantity).
        $stock = $data['stock'] ?? [];
        if (!empty($stock)) {
            try {
                $existing = DB::table('product_warehouse')
                    ->select('product_id', 'warehouse_id')->get()
                    ->mapWithKeys(fn ($r) => [$r->product_id . ':' . $r->warehouse_id => true])
                    ->all();
                $toInsert = [];
                foreach ($stock as $s) {
                    $s = (array) $s;
                    // Re-point a desktop-origin product's cloud id back to its local id so its
                    // stock lands on the right product (INSERT-only skip then keeps local qty).
                    if (isset($productIdRemap[$s['product_id'] ?? null])) {
                        $s['product_id'] = $productIdRemap[$s['product_id']];
                    }
                    $k = ($s['product_id'] ?? '') . ':' . ($s['warehouse_id'] ?? '');
                    if (!isset($existing[$k])) {
                        $toInsert[] = $s;
                    }
                }
                foreach (array_chunk($toInsert, 200) as $chunk) {
                    DB::table('product_warehouse')->insert($chunk);
                }
                $applied['product_warehouse(new only)'] = count($toInsert);
            } catch (\Throwable $e) {
                $this->warn('  product_warehouse: skipped (' . $e->getMessage() . ')');
            }
        }

        // STOCK MOVEMENTS: apply cloud-origin stock CORRECTIONS (Set-stock / cloud adjustments) as
        // signed deltas — qte = max(0, qte + delta). Unlike the insert-only block above this DOES
        // change existing quantities, but safely: it adds a delta rather than overwriting, so a
        // shop's own offline sales (which already lowered qte) are preserved, not clobbered.
        // Idempotent per movement_uuid, floored at 0, resolved by product CODE, and written with a
        // direct qte update — NOT through a controller — so it is never re-queued to the outbox
        // (no bounce-back to the cloud). Products are applied earlier in this pull, so they resolve.
        $movements = (array) ($data['stock_movements'] ?? []);
        if (!empty($movements)) {
            $moved = 0;
            foreach ($movements as $m) {
                $m = (array) $m;
                $uuid = $m['movement_uuid'] ?? null;
                if (!$uuid) {
                    continue;
                }
                try {
                    if (DB::table('stock_movements_applied')->where('movement_uuid', $uuid)->exists()) {
                        continue; // already applied — idempotent
                    }
                    $pid = DB::table('products')->where('code', $m['product_code'] ?? '')
                        ->whereNull('deleted_at')->value('id');
                    if (!$pid) {
                        continue; // product not here yet — retry on a later pull (not marked applied)
                    }
                    $delta = (float) ($m['delta'] ?? 0);
                    $wid   = $m['warehouse_id'] ?? null;
                    $vid   = $m['product_variant_id'] ?? null;
                    $q = DB::table('product_warehouse')->where('product_id', $pid)
                        ->where('warehouse_id', $wid)->whereNull('deleted_at');
                    $vid ? $q->where('product_variant_id', $vid) : $q->whereNull('product_variant_id');
                    $row = $q->first();
                    if ($row) {
                        DB::table('product_warehouse')->where('id', $row->id)
                            ->update(['qte' => max(0, (float) $row->qte + $delta), 'updated_at' => now()]);
                    } elseif ($delta > 0) {
                        DB::table('product_warehouse')->insert([
                            'product_id' => $pid, 'warehouse_id' => $wid, 'product_variant_id' => $vid ?: null,
                            'qte' => max(0, $delta), 'manage_stock' => 1,
                            'company_id' => DB::table('products')->where('id', $pid)->value('company_id'),
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                    DB::table('stock_movements_applied')->insert(['movement_uuid' => $uuid, 'applied_at' => now()]);
                    $moved++;
                } catch (\Throwable $e) {
                    $this->warn('  stock_movement ' . $uuid . ': skipped (' . $e->getMessage() . ')');
                }
            }
            if ($moved > 0) {
                $applied['stock_movements'] = $moved;
            }
        }

        // TOMBSTONES: a master row soft-deleted on the cloud is removed locally too. Matched by
        // natural key (so a desktop-origin row with a different local id is still caught) and
        // idempotent (skips rows already deleted). Soft-delete only — the row stays in the DB, so
        // any transaction that references it keeps working; it's just hidden everywhere.
        $deletions = (array) ($data['deletions'] ?? []);
        $deleted = 0;
        foreach (self::DELETE_KEYS as $table => $keyCol) {
            foreach (($deletions[$table] ?? []) as $row) {
                $row = (array) $row;
                $key = $row[$keyCol] ?? null;
                if ($key === null || $key === '') {
                    continue;
                }
                try {
                    $deleted += DB::table($table)->where($keyCol, $key)->whereNull('deleted_at')
                        ->update(['deleted_at' => now()]);
                } catch (\Throwable $e) {
                    // table/column absent on this install — ignore
                }
            }
        }
        if ($deleted > 0) {
            $applied['deleted'] = $deleted;
        }

        // TRANSACTION tombstones: a non-stock transaction (estimate/expense/deposit) deleted on
        // the cloud → soft-delete the local copy. Transactions have no natural key, so resolve the
        // cloud id back to the local id via the outbox create row's remote_id. Also soft-delete its
        // detail rows. Idempotent (skips already-deleted). Only entities that originated on THIS
        // desktop (and thus have an outbox mapping) can be matched — exactly the ones that exist
        // locally. Stock transactions are not handled here (their delete must reverse stock).
        // A transaction deleted on the cloud → delete the shop's copy too, by running its REAL
        // local destroy() (OfflineEntities 'delete') so stock and account balances reverse exactly
        // as a local delete would — NOT a blind soft-delete. Transactions have no natural key, so
        // the cloud id is mapped back to the local id via the outbox create row's remote_id. Only
        // locally-originated rows (which have that mapping) match — exactly the ones present here.
        $txnDel    = (array) ($data['txn_deletions'] ?? []);
        $txnTables = [
            'sale' => 'sales', 'purchase' => 'purchases',
            'sale_return' => 'sale_returns', 'purchase_return' => 'purchase_returns',
            'adjustment' => 'adjustments', 'transfer' => 'transfers',
            'quotation' => 'quotations', 'expense' => 'expenses', 'deposit' => 'deposits',
            'sale_payment' => 'payment_sales', 'purchase_payment' => 'payment_purchases',
        ];
        $txnDeleted = 0;
        $owner = \App\Models\User::withoutGlobalScopes()->whereNotNull('company_id')
            ->where('statut', 1)->orderBy('id')->first();
        if ($owner) {
            $savedReq = app()->bound('request') ? app('request') : null;
            foreach ($txnDel as $entity => $cloudIds) {
                if (!isset($txnTables[$entity]) || !OfflineEntities::supports($entity)) {
                    continue;
                }
                $table = $txnTables[$entity];
                foreach ((array) $cloudIds as $cloudId) {
                    try {
                        $localId = DB::table('sync_outbox')->where('entity', $entity)->where('op', 'create')
                            ->where('remote_id', $cloudId)->value('local_id');
                        if (!$localId) {
                            continue; // not a locally-originated row
                        }
                        // Idempotent: skip if the local row is already gone/deleted.
                        $live = DB::table($table)->where('id', $localId)->whereNull('deleted_at')->exists();
                        if (!$live) {
                            continue;
                        }
                        $req = new Request();
                        $req->setUserResolver(fn ($g = null) => $owner);
                        Auth::setUser($owner);
                        Auth::guard('api')->setUser($owner);
                        app()->instance('request', $req);
                        OfflineEntities::apply($entity, 'delete', $req, $localId); // runs the real destroy()
                        if (!DB::table($table)->where('id', $localId)->whereNull('deleted_at')->exists()) {
                            $txnDeleted++;
                        }
                    } catch (\Throwable $e) {
                        // e.g. a sale with a local return blocks its delete — leave it, skip quietly
                    }
                }
            }
            if ($savedReq) { app()->instance('request', $savedReq); }
        }
        if ($txnDeleted > 0) {
            $applied['txn_deleted'] = $txnDeleted;
        }

        // FEATURE ACCESS: mirror the company's disabled-feature rows so a super-admin's section
        // toggle on the live site reflects on the shop. FULL REPLACE (delete then insert) so a
        // RE-ENABLE (removed row) propagates too, not just new disables. company_features rows =
        // DISABLED features; get_user_auth derives enabled = catalog minus these.
        $featCid = $data['company_id'] ?? null;
        if ($featCid && array_key_exists('company_features', $data)) {
            try {
                DB::table('company_features')->where('company_id', $featCid)->delete();
                $rows = [];
                foreach ((array) $data['company_features'] as $cf) {
                    $feature = ((array) $cf)['feature'] ?? null;
                    if ($feature !== null && $feature !== '') {
                        $rows[] = ['company_id' => $featCid, 'feature' => $feature, 'created_at' => now(), 'updated_at' => now()];
                    }
                }
                if (!empty($rows)) {
                    DB::table('company_features')->insert($rows);
                }
                $applied['features_disabled'] = count($rows);
            } catch (\Throwable $e) {
                $this->warn('  company_features: skipped (' . $e->getMessage() . ')');
            }
        }

        // PLAN + LIMITS + SUBSCRIPTION: apply the cloud's current plan/limits to the local company
        // row so a plan upgrade/downgrade on the live site reflects on the shop — its user + storage
        // limits and the dashboard/expiry bar refresh on the next online sync (no reinstall). Only
        // writes columns that exist locally (older desktop schemas may lack newer ones); fully guarded.
        if ($featCid && !empty($data['company'])) {
            try {
                $co  = (array) $data['company'];
                $upd = [];
                foreach (['plan', 'seat_limit', 'storage_limit_mb', 'backup_mode', 'is_trial', 'trial_ends_at', 'subscription_ends_at'] as $f) {
                    if (array_key_exists($f, $co)) $upd[$f] = $co[$f];
                }
                if ($upd) {
                    $cols = \Illuminate\Support\Facades\Schema::getColumnListing('companies');
                    $upd  = array_intersect_key($upd, array_flip($cols));
                    if ($upd) {
                        DB::table('companies')->where('id', $featCid)->update($upd);
                        $applied['company_plan'] = $upd['plan'] ?? '(updated)';
                    }
                }
            } catch (\Throwable $e) {
                $this->warn('  company plan/limits: skipped (' . $e->getMessage() . ')');
            }
        }

        // USER CREDENTIALS: propagate cloud password (and active-status) changes DOWN so a
        // super-admin / admin password reset reaches the shop. Matched by email (unique per
        // company), username as a fallback. Only the password HASH + statut are updated — this
        // NEVER creates or deletes local users (those come via the data pack), so roles and
        // permissions are untouched. Idempotent: a row is written only when the hash/status differs.
        $users = (array) ($data['users'] ?? []);
        if (!empty($users)) {
            try {
                $changed = 0;
                foreach ($users as $u) {
                    $u = (array) $u;
                    $hash = $u['password'] ?? null;
                    if (!$hash) { continue; }
                    $email = $u['email'] ?? null;
                    $uname = $u['username'] ?? null;
                    $local = null;
                    if ($email) { $local = DB::table('users')->where('email', $email)->first(); }
                    if (!$local && $uname) { $local = DB::table('users')->where('username', $uname)->first(); }
                    if (!$local) { continue; }
                    $statut = array_key_exists('statut', $u) ? (int) $u['statut'] : (int) $local->statut;
                    if ($local->password !== $hash || (int) $local->statut !== $statut) {
                        DB::table('users')->where('id', $local->id)->update([
                            'password'   => $hash,
                            'statut'     => $statut,
                            'updated_at' => now(),
                        ]);
                        $changed++;
                    }
                }
                if ($changed) { $applied['user_credentials'] = $changed; }
            } catch (\Throwable $e) {
                $this->warn('  user_credentials: skipped (' . $e->getMessage() . ')');
            }
        }

        // LIVE->LOCAL SALES: replay cloud-made sales on the shop via sync_offline_sales — which
        // dedups by (company_id, client_uuid), deducts stock (floored at 0), flags-but-never-blocks
        // oversell, and does NOT capture to the outbox (so a down-synced sale never bounces back up).
        // Products were applied earlier in this pull, so their lines resolve by code.
        $cloudSales = (array) ($data['cloud_sales'] ?? []);
        if (!empty($cloudSales)) {
            $batch = [];
            foreach ($cloudSales as $cs) {
                $cs      = (array) $cs;
                $uuid    = $cs['client_uuid'] ?? null;
                $payload = (array) ($cs['payload'] ?? []);
                if (!$uuid || empty($payload)) {
                    continue;
                }
                if (DB::table('sales')->where('client_uuid', $uuid)->exists()) {
                    continue; // already applied (pre-filter; sync_offline_sales also dedups)
                }
                $payload['client_uuid'] = $uuid;
                $batch[] = $payload;
            }
            if (!empty($batch)) {
                $owner = \App\Models\User::withoutGlobalScopes()->whereNotNull('company_id')
                    ->where('statut', 1)->orderBy('id')->first();
                if ($owner) {
                    $savedReq = app()->bound('request') ? app('request') : null;
                    try {
                        $req = new Request();
                        $req->replace(['sales' => $batch]);
                        $req->setUserResolver(fn ($g = null) => $owner);
                        Auth::setUser($owner);
                        Auth::guard('api')->setUser($owner);
                        app()->instance('request', $req);
                        $resp = app(\App\Http\Controllers\PosController::class)->sync_offline_sales($req);
                        $body = method_exists($resp, 'getData') ? (array) $resp->getData(true) : [];
                        $created = 0;
                        foreach (($body['results'] ?? []) as $r) {
                            if (($r['status'] ?? '') === 'created') {
                                $created++;
                            }
                        }
                        if ($created > 0) {
                            $applied['cloud_sales'] = $created;
                        }
                    } catch (\Throwable $e) {
                        $this->warn('  cloud_sales: skipped (' . $e->getMessage() . ')');
                    } finally {
                        if ($savedReq) {
                            app()->instance('request', $savedReq);
                        }
                    }
                }
            }
        }

        // LIVE->LOCAL other transactions (purchase/sale_return/purchase_return/transfer): replay
        // the cloud-made txns on the shop through sync_ops — which dedups by (company_id,
        // client_uuid) in offline_op_log and applies via the real controller store() (so the stock
        // effect matches the live txn). SyncOutbox::$suppressCapture is set so the replay does NOT
        // re-queue to the outbox (no bounce-back). Products were applied earlier in this pull.
        $cloudTxns = (array) ($data['cloud_txns'] ?? []);
        if (!empty($cloudTxns)) {
            $ops = [];
            foreach ($cloudTxns as $ct) {
                $ct      = (array) $ct;
                $uuid    = $ct['client_uuid'] ?? null;
                $entity  = $ct['entity'] ?? null;
                $payload = (array) ($ct['payload'] ?? []);
                if (!$uuid || !$entity || empty($payload)) {
                    continue;
                }
                if (DB::table('offline_op_log')->where('client_uuid', $uuid)->exists()) {
                    continue; // already applied (pre-filter; sync_ops also dedups)
                }
                $payload['client_uuid'] = $uuid;
                $ops[] = ['client_uuid' => $uuid, 'entity' => $entity, 'op' => ($ct['op'] ?? 'create'), 'payload' => $payload];
            }
            if (!empty($ops)) {
                $owner = \App\Models\User::withoutGlobalScopes()->whereNotNull('company_id')
                    ->where('statut', 1)->orderBy('id')->first();
                if ($owner) {
                    $savedReq = app()->bound('request') ? app('request') : null;
                    \App\Models\SyncOutbox::$suppressCapture = true;
                    try {
                        $req = new Request();
                        $req->replace(['ops' => $ops]);
                        $req->setUserResolver(fn ($g = null) => $owner);
                        Auth::setUser($owner);
                        Auth::guard('api')->setUser($owner);
                        app()->instance('request', $req);
                        $resp = app(\App\Http\Controllers\OfflineSyncController::class)->sync_ops($req);
                        $body = method_exists($resp, 'getData') ? (array) $resp->getData(true) : [];
                        $created = 0;
                        foreach (($body['results'] ?? []) as $r) {
                            if (($r['status'] ?? '') === 'created') {
                                $created++;
                            }
                        }
                        if ($created > 0) {
                            $applied['cloud_txns'] = $created;
                        }
                    } catch (\Throwable $e) {
                        $this->warn('  cloud_txns: skipped (' . $e->getMessage() . ')');
                    } finally {
                        \App\Models\SyncOutbox::$suppressCapture = false;
                        if ($savedReq) {
                            app()->instance('request', $savedReq);
                        }
                    }
                }
            }
        }

        $summary = collect($applied)->map(fn ($n, $t) => "{$t}={$n}")->implode(', ');
        $this->info('Pull complete: ' . ($summary ?: 'nothing to apply') . '.');

        // Last, after all data is written: the super-admin-set password for this shop's own DB.
        if (array_key_exists('desktop_db', $data)) {
            $this->line('  ' . DesktopDbAuth::apply($data['desktop_db']));
        }
        return self::SUCCESS;
    }

    /**
     * Apply pulled products, reconciling by (company_id, code). A product that ORIGINATED on
     * this desktop and round-tripped through the cloud has a DIFFERENT id there; upserting it by
     * id would create a 2nd local product with the same code (unique-index violation). For such
     * a row, update the EXISTING local product by code and keep the local id. Genuinely new /
     * cloud-authored products upsert by id as before.
     *
     * @return array{0:int,1:array<int,int>}  [appliedCount, cloudId=>localId remap]
     */
    /**
     * Apply pulled master rows reconciling by a natural key (code/name) within a company — the
     * generic form of applyProducts for clients/suppliers/categories/brands/units. A row that
     * ORIGINATED on this desktop round-trips with a different cloud id; upserting by id would
     * create a duplicate, so update the EXISTING local row by key and keep the local id. Rows
     * with no local match (cloud-authored) upsert by id as before.
     */
    private function applyByKey(string $table, array $rows, string $keyCol): int
    {
        $local = DB::table($table)->whereNull('deleted_at')
            ->get(['id', 'company_id', $keyCol])
            ->mapWithKeys(fn ($r) => [$r->company_id . '|' . $r->{$keyCol} => $r->id])
            ->all();

        $toUpsert = [];
        $n = 0;
        foreach ($rows as $row) {
            $row = (array) $row;
            $k = ($row['company_id'] ?? '') . '|' . ($row[$keyCol] ?? '');
            $localId = $local[$k] ?? null;
            if ($localId !== null && (int) $localId !== (int) ($row['id'] ?? 0)) {
                $update = $row;
                unset($update['id'], $update[$keyCol], $update['company_id'], $update['created_at']);
                if (!empty($update)) {
                    DB::table($table)->where('id', $localId)->update($update);
                }
                $n++;
            } else {
                $toUpsert[] = $row;
            }
        }
        foreach (array_chunk($toUpsert, 200) as $chunk) {
            $cols   = array_keys($chunk[0]);
            $update = array_values(array_diff($cols, ['id']));
            DB::table($table)->upsert($chunk, ['id'], $update);
            $n += count($chunk);
        }

        return $n;
    }

    private function applyProducts(array $rows): array
    {
        $local = DB::table('products')->whereNull('deleted_at')
            ->get(['id', 'company_id', 'code'])
            ->mapWithKeys(fn ($r) => [$r->company_id . '|' . $r->code => $r->id])
            ->all();

        $remap = [];
        $toUpsert = [];
        $n = 0;
        foreach ($rows as $row) {
            $row = (array) $row;
            $k = ($row['company_id'] ?? '') . '|' . ($row['code'] ?? '');
            $localId = $local[$k] ?? null;
            if ($localId !== null && (int) $localId !== (int) ($row['id'] ?? 0)) {
                $remap[(int) $row['id']] = (int) $localId;
                $update = $row;
                unset($update['id'], $update['code'], $update['company_id'], $update['created_at']);
                if (!empty($update)) {
                    DB::table('products')->where('id', $localId)->update($update);
                }
                $n++;
            } else {
                $toUpsert[] = $row;
            }
        }
        foreach (array_chunk($toUpsert, 200) as $chunk) {
            $cols   = array_keys($chunk[0]);
            $update = array_values(array_diff($cols, ['id']));
            DB::table('products')->upsert($chunk, ['id'], $update);
            $n += count($chunk);
        }

        return [$n, $remap];
    }
}
