<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Client;
use App\Models\Currency;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\product_warehouse;
use App\Models\Provider;
use App\Models\Sale;
use App\Models\SyncOutbox;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/**
 * Desktop-install sync status + manual trigger, for the "last synced / N pending"
 * indicator in the UI. On a cloud server these return role=cloud and zero counts
 * (the UI then hides the widget entirely).
 */
class SyncController extends Controller
{
    /** GET /api/sync/status */
    public function status(Request $request)
    {
        return response()->json($this->snapshot());
    }

    /**
     * GET /api/sync/pull — the cloud serves a desktop install its company's MASTER data
     * (catalog + reference tables) so new products/prices/clients made on the cloud reach
     * the shop. Transactions are NOT included (those flow UP via the outbox). Every query
     * runs through the BelongsToCompany global scope, so a shop only ever gets its own rows.
     *
     * Stock quantities ARE included (so a brand-new product is sellable on arrival), but the
     * desktop's apply step treats them as INSERT-only — it never overwrites the local qty of
     * a product it already has, because local stock reflects the shop's own offline sales.
     */
    public function pull(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        @set_time_limit(120);
        @ini_set('memory_limit', '512M');

        // TOMBSTONES: ids+natural-keys of soft-deleted master rows, so a deletion made on the
        // cloud propagates DOWN (the live rows above exclude deleted rows, so without this the
        // desktop would never learn a row was removed). Matched locally by key (id differs).
        $cid = optional($request->user('api'))->company_id;
        $delKeys = ['products' => 'code', 'clients' => 'code', 'providers' => 'code', 'categories' => 'code', 'brands' => 'name', 'units' => 'name'];
        $deletions = [];
        foreach ($delKeys as $t => $k) {
            $deletions[$t] = \DB::table($t)->where('company_id', $cid)->whereNotNull('deleted_at')->get(['id', $k]);
        }

        // TRANSACTION tombstones — soft-deleted ids per entity. A deletion on the live site
        // removes the shop's copy too. Matched locally via the outbox's remote_id→local_id map
        // (transactions have no natural key). The shop applies each by running its REAL local
        // destroy() so stock/account balances reverse correctly (not a blind soft-delete).
        $txnDelTables = [
            'sale' => 'sales', 'purchase' => 'purchases',
            'sale_return' => 'sale_returns', 'purchase_return' => 'purchase_returns',
            'adjustment' => 'adjustments', 'transfer' => 'transfers',
            'quotation' => 'quotations', 'expense' => 'expenses', 'deposit' => 'deposits',
            'sale_payment' => 'payment_sales', 'purchase_payment' => 'payment_purchases',
        ];
        // Only RECENT deletions (last 30 days) travel as tombstones: bounds the payload and, more
        // importantly, stops a pull from "catching up" by destroying local copies of long-ago
        // cloud-deleted transactions (which would wrongly re-reverse stock). A shop syncs often, so
        // 30 days is ample; the UP path remains the source of truth for a shop's own transactions.
        $since = now()->subDays(30);
        $txnDeletions = [];
        foreach ($txnDelTables as $entity => $table) {
            $txnDeletions[$entity] = \DB::table($table)->where('company_id', $cid)
                ->whereNotNull('deleted_at')->where('deleted_at', '>=', $since)->pluck('id');
        }

        return response()->json([
            'success'      => true,
            'generated_at' => now()->toIso8601String(),
            'warehouses'         => Warehouse::whereNull('deleted_at')->get(),
            'categories'         => Category::whereNull('deleted_at')->get(),
            'brands'             => Brand::whereNull('deleted_at')->get(),
            'units'              => Unit::whereNull('deleted_at')->get(),
            'currencies'         => Currency::all(),
            'accounts'           => Account::whereNull('deleted_at')->get(),
            'expense_categories' => ExpenseCategory::whereNull('deleted_at')->get(),
            'suppliers'          => Provider::whereNull('deleted_at')->get(),
            'clients'            => Client::whereNull('deleted_at')->get(),
            'products'           => Product::whereNull('deleted_at')->get(),
            'product_variants'   => ProductVariant::all(),
            'stock'              => product_warehouse::whereNull('deleted_at')->get(),
            'deletions'          => $deletions,
            'txn_deletions'      => $txnDeletions,
            // Cloud-origin stock CORRECTIONS (Set-stock / cloud adjustments) as signed deltas.
            // Applied on the shop as qte = max(0, qte + delta) so a central correction reaches
            // the shop without overwriting its own offline sales. Last-30-day window (same bound
            // as txn_deletions); idempotent per movement_uuid on the desktop.
            'stock_movements'    => \DB::table('stock_movements')->where('company_id', $cid)
                ->where('created_at', '>=', now()->subDays(30))->orderBy('id')->get(),
            // Per-company FEATURE ACCESS (rows = DISABLED features). Sent so a super-admin toggling
            // a section on the live site reflects on the shop. company_id lets the desktop full-
            // replace its rows — so re-enabling (removing a row) propagates too.
            'company_id'         => $cid,
            'company_features'   => \DB::table('company_features')->where('company_id', $cid)->get(['feature']),
            // PLAN + LIMITS + SUBSCRIPTION: the shop's current plan, its user/storage limits and
            // trial/renewal dates. Sent so a super-admin's plan upgrade/downgrade on the live site
            // reaches the desktop — its seat + storage limits and the dashboard/expiry bar refresh
            // on the next online sync (the features above already sync; this makes the LIMIT NUMBERS
            // and subscription follow too, with no reinstall). Null-safe if a column is missing.
            'company'            => \DB::table('companies')->where('id', $cid)->first([
                'id', 'plan', 'seat_limit', 'storage_limit_mb', 'backup_mode',
                'is_trial', 'trial_ends_at', 'subscription_ends_at',
            ]),
            // USER CREDENTIALS: this company's users with their current password hash + active flag,
            // so a cloud-side password reset (super-admin or admin) propagates DOWN to the shop. The
            // desktop matches by email/username and updates ONLY the password/statut — it never
            // creates or deletes local users (those still come via the data pack).
            'users'              => \DB::table('users')->where('company_id', $cid)->whereNull('deleted_at')
                ->get(['username', 'email', 'password', 'statut']),
            // LIVE->LOCAL sale sync: sales created ON the cloud for this company (last 30 days),
            // each as a ready-to-replay create_pos payload + its client_uuid. The shop applies them
            // via sync_offline_sales (dedup by (company_id, client_uuid), stock deducted + floored
            // at 0, NO outbox capture so no bounce-back). Only sync_origin='cloud' is sent — a shop's
            // own sales (sync_origin='desktop') are never sent back to it.
            'cloud_sales'        => $this->cloudSalesForPull($cid),
            // LIVE->LOCAL other transactions (purchase / sales-return / purchase-return / transfer):
            // the EXACT create payloads of this company's cloud-made txns (last 30 days), captured in
            // cloud_outbox at create time. The shop replays each verbatim through sync_ops (dedup by
            // client_uuid in offline_op_log, capture suppressed -> no bounce-back). Verbatim replay =
            // the stock effect matches the live txn exactly.
            'cloud_txns'         => $this->cloudTxnsForPull($cid),
            // Password for the shop's bundled MariaDB, set from the super-admin panel (null = none).
            'desktop_db'         => $this->desktopDbForPull($request, $cid),
        ]);
    }

    /**
     * The site's desktop DB password {version, password}. The shop sends back the version it has
     * applied (X-Desktop-Db-Version) so the super-admin panel can show it took effect.
     */
    private function desktopDbForPull(Request $request, $cid): ?array
    {
        if (!$cid || !\Schema::hasColumn('companies', 'desktop_db_password')) {
            return null;
        }
        $company = \App\Models\Company::find($cid);
        if (!$company) {
            return null;
        }

        $reported = $request->header('X-Desktop-Db-Version');
        if ($reported !== null && ctype_digit((string) $reported)
            && (int) $reported !== (int) $company->desktop_db_password_applied_version) {
            $company->forceFill([
                'desktop_db_password_applied_version' => (int) $reported,
                'desktop_db_password_applied_at'      => now(),
            ])->save();
        }

        return [
            'version'  => (int) $company->desktop_db_password_version,
            'password' => (string) ($company->desktop_db_password ?? ''),
        ];
    }

    /** Serve this company's cloud-made transaction payloads (last 30 days) for down-sync. */
    private function cloudTxnsForPull($cid): array
    {
        if (!$cid) {
            return [];
        }
        try {
            return \DB::table('cloud_outbox')
                ->where('company_id', $cid)
                ->where('created_at', '>=', now()->subDays(30))
                ->orderBy('id')
                ->get()
                ->map(fn ($r) => [
                    'entity'      => $r->entity,
                    'op'          => $r->op,
                    'client_uuid' => $r->client_uuid,
                    'payload'     => json_decode($r->payload, true),
                ])->all();
        } catch (\Throwable $e) {
            return []; // cloud_outbox missing (pre-migration) — serve nothing, never 500 a pull
        }
    }

    /**
     * Build replayable payloads for the cloud-made sales of a company (last 30 days). Each entry is
     * {client_uuid, payload} where payload is the create_pos body reconstructed from the sale + its
     * details (product resolved by CODE so it lands on the right row on the shop). Mirrors
     * SyncBackfill::buildPayload. 30-day window bounds the set; the desktop dedups by client_uuid so
     * re-sending an already-applied sale is a cheap no-op.
     */
    private function cloudSalesForPull($cid): array
    {
        if (!$cid) {
            return [];
        }
        $out = [];
        try {
            $sales = \DB::table('sales')
                ->where('company_id', $cid)
                ->where('sync_origin', 'cloud')
                ->whereNull('deleted_at')
                ->where('created_at', '>=', now()->subDays(30))
                ->whereNotNull('client_uuid')
                ->orderBy('id')
                ->get();
            foreach ($sales as $s) {
                $payload = $this->buildSalePayload($s);
                if ($payload !== null) {
                    $out[] = ['client_uuid' => $s->client_uuid, 'payload' => $payload];
                }
            }
        } catch (\Throwable $e) {
            // sync_origin column missing (pre-migration) or any error — serve nothing, never 500 a pull
        }
        return $out;
    }

    /** Reconstruct a create_pos payload from a sale + its details (product keyed by code). */
    private function buildSalePayload($s): ?array
    {
        $rows = \DB::table('sale_details')->where('sale_id', $s->id)->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $details = [];
        $i = 0;
        foreach ($rows as $d) {
            $i++;
            $p     = \DB::table('products')->where('id', $d->product_id)->first();
            $unit  = \DB::table('units')->where('id', $d->sale_unit_id)->value('ShortName');
            $price = (float) $d->price;
            $details[] = [
                'current'             => 100000,   // stock hint only; the shop floors against its own stock
                'fix_stock'           => 100000,
                'quantity'            => (float) $d->quantity,
                'code'                => $p->code ?? null,
                'product_variant_id'  => $d->product_variant_id,
                'discount'            => 0,
                'DiscountNet'         => 0,
                'discount_Method'     => '1',
                'discount_mode'       => 'percent',
                'discount_input'      => 0,
                'discount_flat_input' => 0,
                'keep_stock'          => false,
                'product_id'          => (int) $d->product_id,
                'product_type'        => $p->type ?? 'is_single',
                'name'                => $p->name ?? null,
                'Net_price'           => $price,
                'Total_price'         => $price,
                'Unit_price'          => $price,
                'taxe'                => 0,
                'tax_method'          => '1',
                'tax_percent'         => 0,
                'unitSale'            => $unit,
                'fix_price'           => $price,
                'sale_unit_id'        => (int) $d->sale_unit_id,
                'is_imei'             => 0,
                'imei_number'         => null,
                'detail_id'           => $i,
                'subtotal'            => (float) $d->total,
            ];
        }
        $gt = (float) $s->GrandTotal;
        // Preserve the sale's ACTUAL paid amount so a partial sale stays partial on the shop (a
        // later cloud payment then tops it up). Fully-paid sales are unchanged (paid == GrandTotal).
        $paid = isset($s->paid_amount) ? min((float) $s->paid_amount, $gt) : $gt;
        return [
            'client_id'           => (int) $s->client_id,
            'warehouse_id'        => (int) $s->warehouse_id,
            'tax_rate'            => 0,
            'TaxNet'              => 0,
            'discount'            => 0,
            'discount_percentage' => 0,
            'shipping'            => 0,
            'notes'               => null,
            'customer_name'       => $s->customer_name ?? null,
            'customer_phone'      => $s->customer_phone ?? null,
            'customer_address'    => $s->customer_address ?? null,
            'note'                => null,
            'details'             => $details,
            'GrandTotal'          => $gt,
            'payment'             => [
                'Reglement'       => 'cash',
                'amount'          => $paid,
                'received_amount' => null,
                'account_id'      => null,
                'notes'           => null,
            ],
            'account_id'      => null,
            'amount'          => number_format($paid, 2, '.', ''),
            'received_amount' => number_format($paid, 2, '.', ''),
            'change'          => '0.00',
        ];
    }

    /** POST /api/sync/push_now — run a sync pass right now (desktop only). */
    public function pushNow(Request $request)
    {
        if (config('sync.role') !== 'desktop') {
            return response()->json(['ran' => false, 'message' => 'This is not a desktop install.'] + $this->snapshot(), 400);
        }

        // Push local changes UP, then pull master-data changes DOWN, so a background sync is
        // two-way — cloud edits (prices, new products, feature access) reach the shop without a
        // restart. Pull failures are non-fatal (push already succeeded; pull retries next pass).
        Artisan::call('sync:push');
        $output = trim(Artisan::output());

        try {
            Artisan::call('sync:pull');
            $output .= "\n" . trim(Artisan::output());
        } catch (\Throwable $e) {
            $output .= "\npull skipped: " . $e->getMessage();
        }

        return response()->json(['ran' => true, 'output' => $output] + $this->snapshot());
    }

    /** Build the current outbox snapshot. Safe on the cloud (no table / role=cloud). */
    private function snapshot(): array
    {
        $role = config('sync.role', 'cloud');

        if ($role !== 'desktop') {
            return ['role' => $role, 'pending' => 0, 'failed' => 0, 'synced' => 0, 'last_synced_at' => null, 'last_error' => null];
        }

        $token = \App\Support\SyncToken::health();
        // Per-device license state (fail-open until the cloud asserts licensing). Drives the
        // Activation / Locked screens + badge, right beside the token-health "Setup needed" badge.
        // Refresh from the cloud (debounced) when online so a super-admin block/activation lands
        // within this poll cycle, not only on the next app restart.
        if ($this->cloudReachable()) {
            \App\Support\DesktopLicense::refreshIfStale();
        }
        $lic = \App\Support\DesktopLicense::gate();

        try {
            return [
                'role'           => 'desktop',
                'online'         => $this->cloudReachable(),
                'pending'        => SyncOutbox::whereIn('status', ['pending', 'error'])->count(),
                'failed'         => SyncOutbox::where('status', 'failed')->count(),
                // 'skipped' = ops the cloud permanently couldn't apply (duplicate/unresolvable). Terminal
                // and benign — reported separately so the UI shows a CALM "N skipped" note, not a red error.
                'skipped'        => SyncOutbox::where('status', 'skipped')->count(),
                'last_skipped'   => SyncOutbox::where('status', 'skipped')->orderByDesc('id')->value('last_error'),
                'synced'         => SyncOutbox::where('status', 'synced')->count(),
                'last_synced_at' => SyncOutbox::where('status', 'synced')->max('synced_at'),
                'last_error'     => SyncOutbox::whereIn('status', ['error', 'failed'])->orderByDesc('id')->value('last_error'),
                'token_ok'       => $token['ok'],
                'token_reason'   => $token['reason'],
                'license_ok'     => $lic['ok'],
                'license_status' => $lic['status'],   // active | blocked | needs_activation
                'license_reason' => $lic['reason'],
            ];
        } catch (\Throwable $e) {
            // sync_outbox not migrated yet — treat as nothing queued.
            return ['role' => 'desktop', 'online' => $this->cloudReachable(), 'pending' => 0, 'failed' => 0, 'synced' => 0, 'last_synced_at' => null, 'last_error' => null, 'token_ok' => $token['ok'], 'token_reason' => $token['reason'], 'license_ok' => $lic['ok'], 'license_status' => $lic['status'], 'license_reason' => $lic['reason']];
        }
    }

    /**
     * Is the CLOUD reachable from this desktop (i.e. does the shop have internet)? Used to show
     * a truthful Online/Offline badge on the desktop app — its LOCAL server is always up, so the
     * normal connectivity ping can never report offline. Any HTTP response from the cloud (even
     * 401/503) means reachable; only a connection failure (no internet) means offline. Cached a
     * few seconds so the 20s status poll doesn't pay the probe every time.
     */
    private function cloudReachable(): bool
    {
        $cacheFile = storage_path('framework/cache/cloud_health.json');
        $now = time();
        if (is_file($cacheFile)) {
            $c = @json_decode(@file_get_contents($cacheFile), true);
            if (is_array($c) && isset($c['at'], $c['up']) && ($now - (int) $c['at']) < 12) {
                return (bool) $c['up'];
            }
        }

        $up = false;
        $base = rtrim((string) config('sync.base_url', env('CLOUD_SYNC_BASE_URL', '')), '/');
        if ($base !== '') {
            try {
                \Illuminate\Support\Facades\Http::withOptions(['verify' => \App\Support\CloudCa::verify()])
                    ->connectTimeout(4)->timeout(8)->get($base . '/api/ping');
                $up = true; // got any response → the cloud host is reachable (internet is up)
            } catch (\Throwable $e) {
                $up = false; // connection failed → no internet / cloud down
            }
        }

        @file_put_contents($cacheFile, json_encode(['up' => $up, 'at' => $now]), LOCK_EX);
        return $up;
    }
}
