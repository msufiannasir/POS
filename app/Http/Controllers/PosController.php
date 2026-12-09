<?php

namespace App\Http\Controllers;
use App\Models\Account;
use App\Models\User;
use App\Models\UserWarehouse;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Client;
use App\Models\PaymentSale;
use App\Models\Product;
use App\Models\Setting;
use App\Models\PosSetting;
use App\Models\ProductVariant;
use App\Models\product_warehouse;
use App\Models\PaymentWithCreditCard;
use App\Models\Role;
use App\Models\Unit;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\DraftSale;
use App\Models\DraftSaleDetail;
use App\Models\Warehouse;
use App\Support\OfflineSpool;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Stripe;
use Stripe\Exception\ApiErrorException;

class PosController extends BaseController
{

    //------------ Create New  POS --------------\\

    public function CreatePOS(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        request()->validate([
            'client_id' => 'required',
            'warehouse_id' => 'required',
            'payment.amount' => 'required',
        ]);

        // Derive the tenant from the warehouse when the super-admin sells with NO site
        // selected, so the sale header AND its line items get a real company_id. Without
        // this the sale is stamped company_id=NULL and then FAILS the product-ownership
        // guard ("product does not belong to your company") — a 422 that the Quick Sale
        // frontend turns into a stuck "Pending" offline save. Mirrors the SAME bind every
        // other write path already does (SalesController, Purchases, Returns, offline sync).
        // No-op for normal tenant users (their currentCompany is already bound).
        \App\Support\Tenant::ensureBoundFromWarehouse($request->warehouse_id);

        // Block over-selling: check the ACTUAL warehouse stock now, before writing
        // anything. This is authoritative — it catches quantities split across several
        // bills / held bills / tabs (and even a second cashier), because it reads the
        // live stock at the moment of payment. Lines flagged keep_stock are exempt.
        $stockError = $this->check_stock($request);
        if ($stockError !== null) {
            return response()->json(['success' => false, 'message' => $stockError], 422);
        }

        try {
            $item = \DB::transaction(function () use ($request) {

                $order = $this->create_pos_sale($request);
                // enforceStock=true → atomic locked oversell guard on the online path.
                $serverLineSum = $this->store_sale_details($order, $request['details'], true);

                // INTEGRITY: validate the client GrandTotal against a server recompute
                // (line subtotal − order discount [fixed + %] + order tax + shipping).
                // Tolerance covers the POS Math.ceil round-up plus float rounding.
                $discPct  = min(max((float) $request->discount_percentage, 0), 100);
                $discAmt  = max((float) $request->discount, 0) + ($serverLineSum * $discPct / 100);
                $afterDisc = max($serverLineSum - $discAmt, 0);
                // Order-level tax: a percentage of the post-discount subtotal (tax_rate) PLUS any
                // fixed tax amount (tax_amount). Quick Sale sends one or the other; both are summed
                // here so a fixed-amount tax passes the integrity check the same as a percentage.
                $taxAmt   = ($afterDisc * ((float) $request->tax_rate) / 100) + max((float) $request->tax_amount, 0);
                $serverGrand = $afterDisc + $taxAmt + (float) $request->shipping;
                $clientGrand = (float) $request->GrandTotal;
                if ($clientGrand < 0 || abs($clientGrand - $serverGrand) > 2.0) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'GrandTotal' => 'Total mismatch: expected ' . round($serverGrand, 2) . ' but received ' . round($clientGrand, 2) . '.',
                    ]);
                }

                $sale = Sale::findOrFail($order->id);
                $this->authorize_record($request, $sale);
                $this->record_sale_payment($request, $sale);

                return $order->id;

            }, 10);

        // Stripe refused the charge: the transaction rolled back, so no sale,
        // no stock movement and no payment were persisted.
        } catch (ApiErrorException $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }

        // DESKTOP ONLY: record this sale into the outbox so it can be pushed up to the
        // cloud when internet is available. captureEnabled() is false on the cloud, so
        // this is a no-op there. The stored payload is the exact create_pos body, which
        // the cloud replays verbatim through pos/offline_sync (dedup on client_uuid).
        if (\App\Models\SyncOutbox::captureEnabled()) {
            $saleRow = Sale::find($item);
            \App\Models\SyncOutbox::record(
                'sale',
                $request->all(),
                optional($request->user('api'))->company_id,
                $item,
                $saleRow ? $saleRow->Ref : null
            );
        }

        // MOBILE SALE: this Quick Sale bill was loaded from a phone "Sell here" request → mark that
        // request approved + carry its payment-proof photo onto the completed sale. Best-effort; a
        // failure here must never undo the (already committed) sale.
        if ($request->filled('mobile_sale_id')) {
            try {
                $saleForReq = Sale::find($item);
                $req = \App\Models\MobileSaleRequest::where('company_id', optional($saleForReq)->company_id)
                    ->where('id', (int) $request->input('mobile_sale_id'))->first();
                if ($req && $req->status !== 'approved') {
                    $req->update([
                        'status'      => 'approved',
                        'sale_id'     => $item,
                        'approved_by' => optional($request->user('api'))->id,
                        'approved_at' => now(),
                    ]);
                    if ($req->proof_path) {
                        app(\App\Http\Controllers\MobilePosController::class)
                            ->attachProofToSale((int) $item, $req->proof_path, optional($request->user('api'))->id);
                    }
                }
            } catch (\Throwable $e) { /* best-effort — the sale is already saved */ }
        }

        // KEEP THE BILL: attach the scanned bill (kept as a pending proof) to this sale, so it shows
        // in the sale's Payment Proof card. Best-effort — never undo an already-committed sale.
        if ($request->filled('bill_scan_id')) {
            try {
                $att = \App\Models\CreditAttachment::where('id', (int) $request->input('bill_scan_id'))
                    ->where('type', 'bill_pending')->first();   // company-scoped by the model
                if ($att) {
                    $att->type   = 'sale';
                    $att->ref_id = (int) $item;
                    $att->save();
                }
            } catch (\Throwable $e) { /* best-effort */ }
        }

        // AUDIT: flag an unusually large order-level discount (≥ 20%) so the owner can
        // see which staff gave big discounts (activity log + staff-activity alert).
        $grand   = (float) $request->GrandTotal;
        $flatDsc = (float) $request->discount;
        $pctDsc  = (float) $request->discount_percentage;
        $effPct  = $pctDsc > 0 ? $pctDsc : (($grand + $flatDsc) > 0 ? ($flatDsc / ($grand + $flatDsc)) * 100 : 0);
        if ($effPct >= 20) {
            \App\Models\ActivityLog::record(
                'discount.large',
                'Large discount ' . round($effPct, 1) . '% on a sale of ' . round($grand, 2),
                'sale', $item, true,
                ['pct' => round($effPct, 1), 'amount' => $grand]
            );
        }

        return response()->json(['success' => true, 'id' => $item]);

    }

    //------------- OFFLINE SYNC: replay queued offline POS sales (idempotent) -----------\\
    //
    // Phase 1.3 of the offline plan. Accepts a BATCH of sales that a device made while
    // offline. Each element is the EXACT payload the device would have POSTed to
    // pos/create_pos, plus a device-minted `client_uuid`. We replay every sale through
    // the SAME private methods used online (create_pos_sale + store_sale_details +
    // record_sale_payment), so tenant stamping, Ref assignment, stock movement and
    // payment are guaranteed identical to a normal POS sale — one code path, no drift.
    //
    // Server-authoritative: Ref (getNumberOrder), company_id (BelongsToCompany scope)
    // and user_id (Auth::user) always come from the authenticated token, never device
    // data. Idempotent: (company_id, client_uuid) is UNIQUE, so a sale uploaded twice
    // (e.g. lost acknowledgement) is returned as `duplicate`, never created twice.
    // Overselling is NOT blocked here — offline devices can't see live stock — instead
    // any shortage is FLAGGED for the admin (decision #3 in the build plan).
    public function sync_offline_sales(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        $user    = $request->user('api') ?: Auth::user();
        $sales   = (array) $request['sales'];
        $results = [];

        foreach ($sales as $payload) {
            $uuid = isset($payload['client_uuid']) ? $payload['client_uuid'] : null;

            if (empty($uuid)) {
                $results[] = ['client_uuid' => null, 'status' => 'error', 'message' => 'Missing client_uuid'];
                continue;
            }

            // Resolve the sale's company UP-FRONT — needed to tenant-scope the dedup lookup,
            // enforce the offline toggle, and stamp the rows. Normally the syncing user's
            // company; for a super-admin with no tenant bound, derived from the sale's warehouse.
            $saleCompanyId = $user->company_id;
            if (!$saleCompanyId) {
                $wh0 = Warehouse::find($payload['warehouse_id'] ?? null);
                $saleCompanyId = $wh0 ? $wh0->company_id : null;
            }
            // No resolvable tenant → refuse rather than run an UNSCOPED dedup. For a
            // super-admin/unbound caller an unscoped Sale::where('client_uuid') would match
            // ANY company's sale with this uuid and leak its server_id/Ref (and drop the write).
            if (!$saleCompanyId) {
                $results[] = ['client_uuid' => $uuid, 'status' => 'error', 'message' => 'No tenant could be resolved for this offline sale.'];
                continue;
            }

            // Already synced? (tenant-scoped) — return the existing record, never duplicate.
            $existing = Sale::where('company_id', $saleCompanyId)->where('client_uuid', $uuid)->first();
            if ($existing) {
                $results[] = ['client_uuid' => $uuid, 'server_id' => $existing->id, 'Ref' => $existing->Ref, 'status' => 'duplicate'];
                continue;
            }

            // SERVER-SIDE ENFORCEMENT of the per-company offline toggle. The client block
            // (quick_sale.vue) can be bypassed by a stale session, so this is authoritative:
            // if offline mode is DISABLED for this sale's company, refuse to persist the
            // queued offline sale.
            if ($saleCompanyId) {
                $co0 = \App\Models\Company::find($saleCompanyId);
                if ($co0 && isset($co0->offline_enabled) && (int) $co0->offline_enabled === 0) {
                    $results[] = [
                        'client_uuid' => $uuid,
                        'status'      => 'rejected',
                        'message'     => 'Offline mode is disabled for this company — the offline sale was not accepted.',
                    ];
                    continue;
                }
            }

            // Rebuild the original create_pos request from the queued payload so we can
            // reuse the exact online persistence methods unchanged.
            $saleReq = new Request();
            $saleReq->replace((array) $payload);
            $saleReq->setUserResolver(function ($guard = null) use ($user) { return $user; });

            // Warehouse-company fallback: when the syncing user has NO tenant bound
            // (e.g. a platform super-admin whose company_id is NULL), derive the company
            // from the sale's warehouse and bind it, so the sale header, its line items
            // AND its payment are all stamped with a real company_id — otherwise the
            // tenant scope hides the line items on the invoice. No-op for normal company
            // users (currentCompany already bound by the ResolveTenant middleware).
            $boundHere = false;
            if (!app()->bound('currentCompany')) {
                $wh = Warehouse::find($saleReq->warehouse_id);
                if ($wh && $wh->company_id) {
                    $co = \App\Models\Company::find($wh->company_id);
                    if ($co) {
                        app()->instance('currentCompany', $co);
                        $boundHere = true;
                    }
                }
            }

            try {
                // Flag (do NOT block) overselling: compare against live stock so the admin
                // can be told a line went short. The sale is still persisted.
                $stockConflict = $this->check_stock($saleReq);

                $order = \DB::transaction(function () use ($saleReq) {
                    $o = $this->create_pos_sale($saleReq);            // sets client_uuid from payload
                    $this->store_sale_details($o, $saleReq['details']);
                    $sale = Sale::findOrFail($o->id);
                    $this->record_sale_payment($saleReq, $sale);      // cash only while offline
                    return $o;
                }, 10);

                $results[] = [
                    'client_uuid'    => $uuid,
                    'server_id'      => $order->id,
                    'Ref'            => $order->Ref,
                    'status'         => 'created',
                    'stock_conflict' => $stockConflict,               // null when fine; message when oversold
                ];
            } catch (\Throwable $e) {
                // If a concurrent request slipped the same UUID past the read check, the
                // UNIQUE index rejects it — treat that as a duplicate (retry-safe), not an error.
                $dup = Sale::where('client_uuid', $uuid)->first();
                if ($dup) {
                    $results[] = ['client_uuid' => $uuid, 'server_id' => $dup->id, 'Ref' => $dup->Ref, 'status' => 'duplicate'];
                } else {
                    // Surface WHY an offline sale can't replay (was silently swallowed before) so a
                    // stuck spool entry can be diagnosed instead of retrying forever.
                    \Log::error('offline sale replay failed [uuid=' . $uuid . ']: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
                    $results[] = ['client_uuid' => $uuid, 'status' => 'error', 'message' => $e->getMessage()];
                }
            } finally {
                // Restore context so the next queued sale re-derives its own company and a
                // normal user's binding is never left altered.
                if ($boundHere) {
                    app()->forgetInstance('currentCompany');
                }
            }
        }

        return response()->json([
            'success'   => true,
            'synced_at' => Carbon::now()->toIso8601String(),
            'results'   => $results,
        ]);
    }

    //------------- OFFLINE BOOTSTRAP: tenant snapshot to build sales with no internet -----------\\
    //
    // Phase 1.4. Returns everything quick_sale.vue needs to make a sale offline:
    // reference data (warehouses, clients, categories, brands, units, accounts) plus a
    // point-in-time stock snapshot (products + per-warehouse quantities). The device
    // caches this in IndexedDB and refreshes it whenever it is online. All data is
    // tenant-scoped automatically by the BelongsToCompany global scope.
    public function offline_bootstrap(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        return response()->json([
            'success'      => true,
            'generated_at' => Carbon::now()->toIso8601String(),
            'warehouses'   => Warehouse::where('deleted_at', '=', null)->get(),
            'clients'      => Client::where('deleted_at', '=', null)->get(),
            'categories'   => Category::where('deleted_at', '=', null)->get(),
            'brands'       => Brand::where('deleted_at', '=', null)->get(),
            'units'        => Unit::where('deleted_at', '=', null)->get(),
            'accounts'     => Account::where('deleted_at', '=', null)->get(),
            'suppliers'    => \App\Models\Provider::where('deleted_at', '=', null)->get(),
            'products'     => Product::where('deleted_at', '=', null)->get(),
            'stock'        => product_warehouse::where('deleted_at', '=', null)->get(),
        ]);
    }

    //------------- CONNECTIVITY HEARTBEAT -----------\\
    // Lightweight endpoint the device pings to tell "real internet + API reachable"
    // from "on Wi-Fi but no internet". A 200 also means the session is still valid, so
    // it doubles as the online revalidation that resets the 90-hour offline window.
    public function ping(Request $request)
    {
        // 200 ONLY when the database is reachable (server up + DB up). If the DB is down
        // (e.g. XAMPP/MySQL stopped) return 503 so the app switches to OFFLINE and queues
        // sales instead of failing against a dead DB. Public route → no auth/401.
        //
        // FAIL FAST: probe the DB's TCP port with a short-timeout socket BEFORE touching PDO.
        // When MySQL is down, a PDO/Laravel connect sits in TCP SYN_SENT for ~10-20s on
        // Windows (PDO::ATTR_TIMEOUT is NOT honored for the connect phase by mysqlnd), which
        // would stall the app's switch to offline. fsockopen's timeout DOES govern the
        // connect, so a dead port returns in ~1.5s → the 503 (→ offline) comes back fast.
        try {
            // Reuse the shared, cached TCP probe so repeated heartbeats don't each pay the
            // socket cost and never touch a dead PDO connect (which hangs on Windows).
            if (!\App\Support\DbHealth::isUp()) {
                // Desktop build: the DB is down — start the bundled MariaDB so the next
                // heartbeat (the SPA polls ping) finds it up and the app proceeds. No-op on
                // cloud/dev. Debounced inside, so repeated 503 heartbeats trigger one start.
                \App\Support\DesktopDb::ensureStarted();
                return response()->json(['ok' => false], 503); // port dead → DB unreachable
            }
            // Port is open → confirm the DB actually answers (not just a stray listener).
            \DB::select('select 1');
            return response()->json(['ok' => true, 'time' => Carbon::now()->toIso8601String()]);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false], 503);
        }
    }

    //------------- OFFLINE TICKET (mint while ONLINE, used to spool while DB is down) ----\\
    //
    // Hands the device a short signed token proving {company_id, user_id}. The device
    // caches it while online and attaches it to /pos/offline_spool posts when the DB is
    // down — so the server can trust WHO the spooled data belongs to WITHOUT the database
    // (verified with APP_KEY only). Runs inside the authed group, so it needs the DB up.
    public function offline_ticket(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        $user      = $request->user('api') ?: Auth::user();
        $companyId = app()->bound('currentCompany') ? app('currentCompany')->id : ($user->company_id ?? null);

        if (empty($companyId)) {
            return response()->json(['success' => false, 'message' => 'No company bound to this user.'], 422);
        }

        return response()->json([
            'success'      => true,
            'ticket'       => OfflineSpool::issueTicket($companyId, $user->id),
            'expires_days' => OfflineSpool::TTL_DAYS,
        ]);
    }

    //------------- OFFLINE SPOOL (PUBLIC, works with the DATABASE DOWN) ------------------\\
    //
    // Safety net so a completed sale/purchase is NEVER lost when MySQL is down but the web
    // server is still up. The device posts each finished transaction here; we verify the
    // APP_KEY-signed ticket (NO database) and append the payload to a durable file
    // (storage/app/offline_spool/company_<id>.jsonl). `php artisan offline:replay` later
    // pushes it into the live DB through the same idempotent path as /pos/offline_sync.
    // IMPORTANT: this method must not touch the database — that is the whole point.
    public function offline_spool(Request $request)
    {
        $auth = OfflineSpool::verifyTicket($request->input('ticket'));
        if (!$auth) {
            return response()->json(['ok' => false, 'error' => 'invalid_ticket'], 401);
        }

        $type    = $request->input('type') === 'purchase' ? 'purchase' : 'sale';
        $payload = $request->input('payload');
        if (!is_array($payload) || empty($payload['client_uuid'])) {
            return response()->json(['ok' => false, 'error' => 'bad_payload'], 422);
        }

        $ok = OfflineSpool::append($auth['company_id'], $auth['user_id'], $type, $payload);

        // 200 when durably written; 507 (insufficient storage) if a size guard rejected it.
        return response()->json(['ok' => $ok, 'spooled' => $ok], $ok ? 200 : 507);
    }

    //------------- RESERVE INVOICE NUMBERS (pre-allocation for offline) -----------\\
    //
    // Hands a device a BLOCK of real, unique invoice numbers to use offline. Each number
    // is inserted into invoice_number_reservations as `reserved`; the UNIQUE
    // (company_id, Ref) index makes this collision-safe even under concurrent requests —
    // a clash is caught and simply retried with a fresh random number, so two parallel
    // reservations can never keep the same number (criterion 14). Numbers are scoped to
    // the company (from the tenant, or the request's warehouse for a super-admin), and
    // are guaranteed not to already exist as a sale.
    public function reserve_invoice_numbers(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        $deviceId = $request->device_id ?: 'unknown';
        $count = (int) ($request->count ?: 500);
        $count = max(1, min($count, 1000)); // cap per call

        // Company: normal user's bound tenant, else derive from the warehouse.
        $companyId = app()->bound('currentCompany') ? app('currentCompany')->id : null;
        if (!$companyId && $request->warehouse_id) {
            $wh = Warehouse::find($request->warehouse_id);
            $companyId = $wh ? $wh->company_id : null;
        }

        $prefix = \App\Support\Tenant::refPrefix('SL');
        $reserved = [];
        $attempts = 0;
        $maxAttempts = $count * 25;

        while (count($reserved) < $count && $attempts < $maxAttempts) {
            $attempts++;
            $ref = $prefix . rand(10000000, 99999999); // 8 digits

            // Skip numbers already used by a real sale for this company.
            if (\DB::table('sales')->where('company_id', $companyId)->where('Ref', $ref)->exists()) {
                continue;
            }
            try {
                \DB::table('invoice_number_reservations')->insert([
                    'company_id' => $companyId, 'Ref' => $ref, 'device_id' => $deviceId,
                    'status' => 'reserved', 'reserved_at' => Carbon::now(),
                    'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
                ]);
                $reserved[] = $ref;
            } catch (\Throwable $e) {
                // UNIQUE(company_id, Ref) rejected it (race or repeated random) → try again.
                continue;
            }
        }

        return response()->json([
            'success'   => true,
            'device_id' => $deviceId,
            'numbers'   => $reserved,
            'count'     => count($reserved),
        ]);
    }

    //------------- get_draft_sales -----------\\

    public function get_draft_sales(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);
        $role = Auth::user()->roles()->first();
        $view_records = Role::findOrFail($role->id)->inRole('record_view');
        // How many items do you want to display.
        $perPage = $request->limit;

        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = 'id';
        $dir = 'DESC';

        $data = array();

        // Check If User Has Permission View  All Records
        $draft_sales = DraftSale::with('client', 'warehouse','user')
            ->where('deleted_at', '=', null)
            ->where(function ($query) use ($view_records) {
                if (!$view_records) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            });
    

        $totalRows = $draft_sales->count();
        if($perPage == "-1"){
            $perPage = $totalRows;
        }
        
        $drafts = $draft_sales->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        foreach ($drafts as $draft) {
            
            $item['id'] = $draft['id'];
            $item['date'] = $draft['date'];
            $item['Ref'] = $draft['Ref'];
            $item['warehouse_name'] = $draft['warehouse']['name'];
            $item['client_name'] = $draft['client']['name'];
            $item['GrandTotal'] = number_format($draft['GrandTotal'], 2, '.', '');
            $item['actions'] = '';
            
            $data[] = $item;
        }
        
    
        return response()->json([
            'totalRows' => $totalRows,
            'draft_sales' => $data,
        ]);
    }
  

    //------------ Create Draft --------------\\

    public function CreateDraft(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        request()->validate([
            'client_id' => 'required',
            'warehouse_id' => 'required',
        ]);

        \DB::transaction(function () use ($request) {
            $order = new DraftSale;

            $order->date = Carbon::now();
            $order->Ref = $this->getNumberOrderDraft();
            $order->client_id = $request->client_id;
            $order->warehouse_id = $request->warehouse_id;
            $order->tax_rate = $request->tax_rate;
            $order->TaxNet = $request->TaxNet;
            $order->discount = $request->discount;
            $order->shipping = $request->shipping;
            $order->GrandTotal = $request->GrandTotal;
            $order->user_id = Auth::user()->id;

            $order->save();

            $data = $request['details'];
            foreach ($data as $key => $value) {

                $unit = Unit::where('id', $value['sale_unit_id'])->first();
                $orderDetails[] = [
                'date' => Carbon::now(),
                'draft_sale_id' => $order->id,
                'sale_unit_id' =>  $value['sale_unit_id'],
                'quantity' => $value['quantity'],
                'product_id' => $value['product_id'],
                'product_variant_id' => $value['product_variant_id'],
                'total' => $value['subtotal'],
                'price' => $value['Unit_price'],
                'TaxNet' => $value['tax_percent'],
                'tax_method' => $value['tax_method'],
                'discount' => $value['discount'],
                'discount_method' => $value['discount_Method'],
                'imei_number' => $value['imei_number'] ?? null,
                ];
            }

            DraftSaleDetail::insert($orderDetails);

        }, 10);

        return response()->json(['success' => true]);
    }

     //------------ remove_draft_sale -------------\\

     public function remove_draft_sale(Request $request, $id)
     {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);
 
         \DB::transaction(function () use ($id, $request) {

             $draft = DraftSale::findOrFail($id);
             $this->authorize_record($request, $draft);

             $draft->details()->delete();
             $draft->update([
                 'deleted_at' => Carbon::now(),
             ]);
 
         }, 10);
 
         return response()->json(['success' => true]);
     }

      //------------ submit_sale_from_draft --------------\\

    public function submit_sale_from_draft(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        request()->validate([
            'client_id' => 'required',
            'warehouse_id' => 'required',
            'payment.amount' => 'required',
        ]);

        $draft = DraftSale::findOrFail($request['draft_sale_id']);
        $this->authorize_record($request, $draft);

        if($draft){

            try {
                $item = \DB::transaction(function () use ($request, $draft) {

                    $order = $this->create_pos_sale($request);
                    $this->store_sale_details($order, $request['details']);

                    $sale = Sale::findOrFail($order->id);
                    $this->authorize_record($request, $sale);
                    $this->record_sale_payment($request, $sale);

                    $draft->details()->delete();
                    $draft->update([
                        'deleted_at' => Carbon::now(),
                    ]);

                    return $order->id;

                }, 10);

            // Stripe refused the charge: the transaction rolled back, so the draft
            // survives and the cashier can retry with another card.
            } catch (ApiErrorException $e) {
                return response()->json(['message' => $e->getMessage()], 500);
            }

            return response()->json(['success' => true, 'id' => $item]);
        }else{
            return response()->json(['success' => false], 404);
        }

    }

    //--------------------- data_draft_convert_sale ------------------------\\

    public function data_draft_convert_sale(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);
        $clients = Client::where('deleted_at', '=', null)->get(['id', 'name', 'customer_type']);
        $settings = Setting::where('deleted_at', '=', null)->with('Client')->first();
        $accounts = Account::where('deleted_at', '=', null)->orderBy('id', 'desc')->get(['id','account_name']);

        $draft_sale_data = DraftSale::with('details.product.unitSale')->where('deleted_at', '=', null)->findOrFail($id);
        $this->authorize_record($request, $draft_sale_data);

          //get warehouses assigned to user
          $user_auth = auth()->user();
          if($user_auth->is_all_warehouses){
             $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);

          }else{
             $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
             $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
          }
        

        if ($draft_sale_data->client_id) {
            if (Client::where('id', $draft_sale_data->client_id)->where('deleted_at', '=', null)->first()) {
                $sale['client_id'] = $draft_sale_data->client_id;
                $client_name = $draft_sale_data['Client']->name;
            } else {
                $sale['client_id'] = '';
                $client_name = '';
            }
        } else {
            $sale['client_id'] = '';
            $client_name = '';
        }

        if ($draft_sale_data->warehouse_id) {
            if (Warehouse::where('id', $draft_sale_data->warehouse_id)->where('deleted_at', '=', null)->first()) {
                $sale['warehouse_id'] = $draft_sale_data->warehouse_id;
            } else {
                $sale['warehouse_id'] = '';
            }
        } else {
            $sale['warehouse_id'] = '';
        }

        $sale['tax_rate'] = $draft_sale_data->tax_rate;
        $sale['TaxNet']   = $draft_sale_data->TaxNet;
        $sale['discount'] = $draft_sale_data->discount;
        $sale['shipping'] = $draft_sale_data->shipping;
        $GrandTotal = $draft_sale_data->GrandTotal;

        $detail_id = 0;
        foreach ($draft_sale_data['details'] as $detail) {

            //check if detail has sale_unit_id Or Null
            if($detail->sale_unit_id !== null){
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
                $data['no_unit'] = 1;
            }else{
                $product_unit_sale_id = Product::with('unitSale')
                ->where('id', $detail->product_id)
                ->first();

                if($product_unit_sale_id['unitSale']){
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }{
                    $unit = NULL;
                }

                $data['no_unit'] = 0;
            }

    
            if ($detail->product_variant_id) {
                $item_product = product_warehouse::where('product_id', $detail->product_id)
                    ->where('deleted_at', '=', null)
                    ->where('product_variant_id', $detail->product_variant_id)
                    ->where('warehouse_id', $draft_sale_data->warehouse_id)
                    ->first();

                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $item_product ? $data['del'] = 0 : $data['del'] = 1;
                $data['product_variant_id'] = $detail->product_variant_id;
                $data['code'] = $productsVariants->code;
                $data['name'] = '['.$productsVariants->name . ']' . $detail['product']['name'];
                
                if ($unit && $unit->operator == '/') {
                $stock = $item_product ? $item_product->qte * $unit->operator_value : 0;
                } else if ($unit && $unit->operator == '*') {
                $stock = $item_product ? $item_product->qte / $unit->operator_value : 0;
                } else {
                $stock = 0;
                }

            } else {
                $item_product = product_warehouse::where('product_id', $detail->product_id)
                    ->where('deleted_at', '=', null)->where('warehouse_id', $draft_sale_data->warehouse_id)
                    ->where('product_variant_id', '=', null)->first();

                $item_product ? $data['del'] = 0 : $data['del'] = 1;
                $data['product_variant_id'] = null;
                $data['code'] = $detail['product']['code'];
                $data['name'] = $detail['product']['name'];

                if ($unit && $unit->operator == '/') {
                    $stock= $item_product ? $item_product->qte * $unit->operator_value : 0;
                } else if ($unit && $unit->operator == '*') {
                $stock = $item_product ? $item_product->qte / $unit->operator_value : 0;
                } else {
                $stock = 0;
                }

            }
            
            $data['id'] = $detail->id;
            $data['fix_stock'] = $detail['product']['type'] !='is_service'?$stock:'---';
            $data['current'] = $detail['product']['type'] !='is_service'?$stock:'---';

            $data['product_type'] = $detail['product']['type'];
            $data['detail_id'] = $detail_id += 1;
            $data['product_id'] = $detail->product_id;
            $data['total'] = $detail->total;
            $data['quantity'] = $detail->quantity;
            $data['qte_copy'] = $detail->quantity;
            $data['etat'] = 'current';
            $data['unitSale'] = $unit?$unit->ShortName:'';
            $data['sale_unit_id'] = $unit?$unit->id:'';
            $data['is_imei'] = $detail['product']['is_imei'];
            $data['imei_number'] = $detail->imei_number;
            $data['subtotal'] = $detail->total;

            if ($detail->discount_method == '2') {
                $data['DiscountNet'] = $detail->discount;
            } else {
                $data['DiscountNet'] = $detail->price * $detail->discount / 100;
            }

            $tax_price = $detail->TaxNet * (($detail->price - $data['DiscountNet']) / 100);
            $data['Unit_price'] = $detail->price;
            
            $data['tax_percent'] = $detail->TaxNet;
            $data['tax_method'] = $detail->tax_method;
            $data['discount'] = $detail->discount;
            $data['discount_Method'] = $detail->discount_method;

            if ($detail->tax_method == '1') {
                $data['Net_price'] = $detail->price - $data['DiscountNet'];
                $data['taxe'] = $tax_price;
                $data['Total_price'] = $data['Net_price'] +  $data['taxe'];
            } else {
                $data['Net_price'] = ($detail->price - $data['DiscountNet'] - $tax_price);
                $data['taxe'] = $detail->price - $data['Net_price'] - $data['DiscountNet'];
                $data['Total_price'] = $data['Net_price'] +  $data['taxe'];
            }

            $details[] = $data;
        }
        
        $categories = Category::where('deleted_at', '=', null)->get(['id', 'name']);
        $brands = Brand::where('deleted_at', '=', null)->get();
        $stripe_key = config('app.STRIPE_KEY');

        return response()->json([
            'stripe_key'     => $stripe_key,
            'brands'         => $brands,
            'warehouse_id'   => $sale['warehouse_id'],
            'client_id'      => $sale['client_id'],
            'client_name'    => $client_name,
            'clients'        => $clients,
            'warehouses'     => $warehouses,
            'categories'     => $categories,
            'accounts'       => $accounts,
            'sale'           => $sale,
            'GrandTotal'           => $GrandTotal,
            'details'        => $details,
        ]);
    }
 

    //------------ Get Products--------------\\

    public function GetProductsByParametre(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        // How many items do you want to display.
        $perPage = $this->products_per_page();

        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $data = array();

        $product_warehouse_data = product_warehouse::where('warehouse_id', $request->warehouse_id)
            ->with('product', 'product.unitSale')
            ->where('deleted_at', '=', null)
            ->where(function ($query) use ($request) {
                return $query->whereHas('product', function ($q) use ($request) {
                    $q->where('not_selling', '=', 0);
                })

                ->where(function ($query) use ($request) {
                    return $query->whereHas('product', function ($q) use ($request) {
                        if (isset($request->product_combo) && $request->product_combo == '1') {
                            $q->whereIn('type', ['is_combo', 'is_single', 'is_variant', 'is_service']);
                        } elseif (!isset($request->product_combo) || $request->product_combo == '0') {
                            $q->whereNotIn('type', ['is_combo']);
                        }
                    });
                })
                ->where(function ($query) use ($request) {
                    if ($request->stock == '1' && $request->product_service == '1') {
                        return $query->where('qte', '>', 0)->orWhere('manage_stock', false);
    
                    }elseif($request->stock == '1' && $request->product_service == '0') {
                        return $query->where('qte', '>', 0)->orWhere('manage_stock', true);
    
                    }else{
                        return $query->where('manage_stock', true);
                    }
                });
            })

        // Filter
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('category_id'), function ($query) use ($request) {
                    return $query->whereHas('product', function ($q) use ($request) {
                        $q->where('category_id', '=', $request->category_id);
                    });
                });
            })
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('brand_id'), function ($query) use ($request) {
                    return $query->whereHas('product', function ($q) use ($request) {
                        $q->where('brand_id', '=', $request->brand_id);
                    });
                });
            });

        $totalRows = $product_warehouse_data->count();

        $product_warehouse_data = $product_warehouse_data
            ->offset($offSet)
            ->limit($perPage)
            ->get();

        foreach ($product_warehouse_data as $product_warehouse) {
            if ($product_warehouse->product_variant_id) {
                $productsVariants = ProductVariant::where('product_id', $product_warehouse->product_id)
                    ->where('id', $product_warehouse->product_variant_id)
                    ->where('deleted_at', null)
                    ->first();

                $item['product_variant_id'] = $product_warehouse->product_variant_id;
                $item['Variant'] = '['.$productsVariants->name . ']' . $product_warehouse['product']->name;
                $item['name'] = '['.$productsVariants->name . ']' . $product_warehouse['product']->name;

                $item['code'] = $productsVariants->code;
                $item['barcode'] = $productsVariants->code;

                $product_price = $product_warehouse['productVariant']->price;

            } else {
                $item['product_variant_id'] = null;
                $item['Variant'] = null;
                $item['code'] = $product_warehouse['product']->code;
                $item['name'] = $product_warehouse['product']->name;
                $item['barcode'] = $product_warehouse['product']->code;

                $product_price =  $product_warehouse['product']->price;

            }
            $item['id'] = $product_warehouse->product_id;
            // Generic salt / formula (e.g. "Paracetamol") so Quick Sale can search by it in pharmacy.
            $item['salt'] = $product_warehouse['product']->salt ?: '';
            // Per-product default discount (pre-filled on the line when added, incl. offline).
            $item['default_discount'] = (float) ($product_warehouse['product']->default_discount ?: 0);
            $item['default_discount_type'] = $product_warehouse['product']->default_discount_type ?: 'percent';
            $firstimage = explode(',', $product_warehouse['product']->image);
            $item['image'] = $firstimage[0];

            if($product_warehouse['product']['unitSale']){

                if ($product_warehouse['product']['unitSale']->operator == '/') {
                    $item['qte_sale'] = $product_warehouse->qte * $product_warehouse['product']['unitSale']->operator_value;
                    $price = $product_price / $product_warehouse['product']['unitSale']->operator_value;

                } else {
                    $item['qte_sale'] = $product_warehouse->qte / $product_warehouse['product']['unitSale']->operator_value;
                    $price = $product_price * $product_warehouse['product']['unitSale']->operator_value;

                }

            }else{
                $item['qte_sale'] = $product_warehouse['product']->type!='is_service'?$product_warehouse->qte:'---';
                $price = $product_price;
            }

            $item['unitSale'] = $product_warehouse['product']['unitSale']?$product_warehouse['product']['unitSale']->ShortName:'';
            $item['qte'] = $product_warehouse['product']->type!='is_service'?$product_warehouse->qte:'---';
            $item['product_type'] = $product_warehouse['product']->type;
            
            if ($product_warehouse['product']->TaxNet !== 0.0) {

                //Exclusive
                if ($product_warehouse['product']->tax_method == '1') {
                    $tax_price = $price * $product_warehouse['product']->TaxNet / 100;

                    $item['Net_price'] = $price + $tax_price;

                    // Inxclusive
                } else {
                    $item['Net_price'] = $price;
                }
            } else {
                $item['Net_price'] = $price;
            }

            $data[] = $item;
        }

        return response()->json([
            'products' => $data,
            'totalRows' => $totalRows,
        ]);
    }

    //--------------------- Get Element POS ------------------------\\

    public function GetELementPos(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);
        $clients = Client::where('deleted_at', '=', null)->get(['id', 'name', 'customer_type']);
        $settings = Setting::where('deleted_at', '=', null)->with('Client')->first();
        $accounts = Account::where('deleted_at', '=', null)->orderBy('id', 'desc')->get(['id','account_name']);

          //get warehouses assigned to user
          $user_auth = auth()->user();
          if($user_auth->is_all_warehouses){
             $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);

             if ($settings->warehouse_id) {
                if (Warehouse::where('id', $settings->warehouse_id)->where('deleted_at', '=', null)->first()) {
                    $defaultWarehouse = $settings->warehouse_id;
                } else {
                    $defaultWarehouse = '';
                }
            } else {
                $defaultWarehouse = '';
            }

          }else{
             $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
             $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);

             if ($settings->warehouse_id) {
                if (Warehouse::where('id', $settings->warehouse_id)->whereIn('id', $warehouses_id)->where('deleted_at', '=', null)->first()) {
                    $defaultWarehouse = $settings->warehouse_id;
                } else {
                    $defaultWarehouse = '';
                }
            } else {
                $defaultWarehouse = '';
            }
          }


      
        

        if ($settings->client_id) {
            if (Client::where('id', $settings->client_id)->where('deleted_at', '=', null)->first()) {
                $defaultClient = $settings->client_id;
                $default_client_name = $settings['Client']->name;
            } else {
                $defaultClient = '';
                $default_client_name = '';
            }
        } else {
            $defaultClient = '';
            $default_client_name = '';
        }
        $categories = Category::where('deleted_at', '=', null)->get(['id', 'name']);
        $brands = Brand::where('deleted_at', '=', null)->get();
        $stripe_key = config('app.STRIPE_KEY');
        $products_per_page = $this->products_per_page();

        // Pay-by-QR (manual confirm): send the shop's own payment numbers so the POS can
        // draw a QR + show the number at checkout. Only the display fields — no secrets.
        $ps = PosSetting::current();
        $payqrImg = function ($file) {
            return $file ? url('/images/' . $file) : '';
        };
        $pos_pay = [
            'enabled'        => (int) $ps->payqr_enabled,
            'easypaisa'      => $ps->payqr_easypaisa,
            'jazzcash'       => $ps->payqr_jazzcash,
            'bank'           => $ps->payqr_bank,
            'raast'          => $ps->payqr_raast,
            'default_method' => $ps->payqr_default_method ?: 'easypaisa',
            // Shop-uploaded QR images (full URLs) — the POS shows these instead of a
            // system-generated QR when present.
            'easypaisa_img'  => $payqrImg($ps->payqr_easypaisa_img),
            'jazzcash_img'   => $payqrImg($ps->payqr_jazzcash_img),
            'bank_img'       => $payqrImg($ps->payqr_bank_img),
            'raast_img'      => $payqrImg($ps->payqr_raast_img),
        ];

        return response()->json([
            'stripe_key' => $stripe_key,
            'brands' => $brands,
            'defaultWarehouse' => $defaultWarehouse,
            'defaultClient' => $defaultClient,
            'default_client_name' => $default_client_name,
            'clients' => $clients,
            'warehouses' => $warehouses,
            'categories' => $categories,
            'accounts'           => $accounts,
            'products_per_page'  => $products_per_page,
            'pos_pay'            => $pos_pay,
            // Shop setting: when ON, the till may sell past available stock (no oversell block).
            'allow_negative_stock' => (int) PosSetting::current()->allow_negative_stock,
        ]);
    }


    //------------ Products per page, falling back when pos_settings has no row --------------\\

    private function products_per_page()
    {
        // `?:` also catches a stored 0, which would otherwise mean limit(0).
        return PosSetting::current()->products_per_page ?: PosSetting::DEFAULTS['products_per_page'];
    }

    //------------ Build & persist the POS Sale header --------------\\

    private function create_pos_sale(Request $request)
    {
        $order = new Sale;

        $order->is_pos = 1;
        $order->date = Carbon::now();
        // Invoice number: if the (offline) sale carries a device pre-allocated number
        // (`reserved_ref`), use it as-is so the receipt's number survives the sync;
        // otherwise fall back to the normal server-generated number. Online sales send
        // no reserved_ref, so their behaviour is exactly as before.
        $order->Ref = !empty($request->reserved_ref)
            ? $request->reserved_ref
            : app('App\Http\Controllers\SalesController')->getNumberOrder();
        // Idempotency key for offline sync: NULL for normal online sales, set to the
        // device-minted UUID when an offline sale is replayed via sync_offline_sales().
        // LIVE->LOCAL sale sync: tag WHERE this sale was born so the cloud serves ONLY its own
        // sales down to the shops (never a shop's sale back to itself). A sale created on the
        // cloud UI has no incoming client_uuid — mint one + tag 'cloud' (flows DOWN). A sale
        // replayed UP from a device carries that device's uuid — tag 'desktop' (never re-sent down).
        if (config('sync.role') === 'cloud' && empty($request->client_uuid)) {
            $order->client_uuid = (string) \Illuminate\Support\Str::uuid();
            $order->sync_origin = 'cloud';
        } else {
            $order->client_uuid = $request->client_uuid;
            $order->sync_origin = 'desktop';
        }
        // Walk-in / offline sales may arrive with no client_id — resolve a valid one so a NULL
        // never hits the NOT-NULL sales.client_id column: shop's default (Settings) if it still
        // exists, else a live "walk-in" client, else the first client.
        $clientId = $request->client_id;
        if (empty($clientId)) {
            $setting = \App\Models\Setting::whereNull('deleted_at')->first();
            if ($setting && $setting->client_id && \App\Models\Client::where('id', $setting->client_id)->whereNull('deleted_at')->exists()) {
                $clientId = $setting->client_id;
            } else {
                $clientId = optional(\App\Models\Client::whereNull('deleted_at')->where('name', 'like', '%walk%')->first())->id
                    ?: optional(\App\Models\Client::whereNull('deleted_at')->orderBy('id')->first())->id;
            }
        }
        $order->client_id = $clientId;
        $order->warehouse_id = $request->warehouse_id;
        $order->tax_rate = $request->tax_rate;
        $order->TaxNet = $request->TaxNet;
        $order->discount = $request->discount;
        // Order-level percentage discount (amount/% toggle on Quick Sale). Stored the
        // same way the main Create Sale does; the GrandTotal already reflects it.
        $order->discount_percentage = $request->discount_percentage;
        $order->shipping = $request->shipping;
        $order->GrandTotal = $request->GrandTotal;
        $order->notes = $request->notes;
        // Walk-in customer details + customer note (shown on the printed invoice).
        // `note` is the invoice "Note:" line; `customer_*` fill Customer Name/Address/Phone.
        $order->customer_name = $request->customer_name;
        $order->customer_phone = $request->customer_phone;
        $order->customer_address = $request->customer_address;
        $order->note = $request->note;
        $order->statut = 'completed';
        $order->payment_statut = 'unpaid';
        $order->user_id = Auth::user()->id;
        // Who/where the sale came from — e.g. "📱 Hamza" when a phone "Sell here" bill was loaded
        // into Quick Sale and completed by the cashier. Null for ordinary till sales.
        $order->sold_by_label = $request->input('sold_by_label') ?: null;

        $order->save();

        // If a pre-allocated number was consumed, mark its reservation as used.
        if (!empty($request->reserved_ref)) {
            \DB::table('invoice_number_reservations')
                ->where('company_id', $order->company_id)
                ->where('Ref', $request->reserved_ref)
                ->update(['status' => 'used', 'used_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        }

        return $order;
    }

    //------------ Insert Sale lines & decrement warehouse stock --------------\\

    //------------ Verify enough stock exists before committing a POS sale ----------\\
    // Returns null when every line is sellable, or a human-readable message listing the
    // products that would go short. Mirrors the unit conversion used by the decrement in
    // store_sale_details so the numbers line up. Products with no warehouse row (stock
    // not tracked) and keep_stock lines are skipped, matching the decrement behaviour.
    /** Shop setting: when ON, sales may exceed available stock (stock can go negative). Default OFF. */
    private function allowNegativeStock(): bool
    {
        try {
            return (bool) \App\Models\PosSetting::current()->allow_negative_stock;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function check_stock(Request $request)
    {
        // Negative sales allowed for this shop → never block on available stock.
        if ($this->allowNegativeStock()) {
            return null;
        }
        $warehouseId = $request->warehouse_id;
        $shortages = [];
        $stockCompanyId = \App\Models\Warehouse::withoutGlobalScopes()->where('id', $warehouseId)->value('company_id');

        foreach ((array) $request['details'] as $value) {
            $value['product_id'] = $this->canonicalProductId($stockCompanyId, $value);
            if (!empty($value['keep_stock'])) {
                continue;                                  // this line won't reduce stock
            }

            $product_warehouse = product_warehouse::where('warehouse_id', $warehouseId)
                ->where('product_id', $value['product_id'])
                ->where('product_variant_id', $value['product_variant_id'])
                ->first();

            if (!$product_warehouse) {
                continue;                                  // stock not tracked → skip
            }

            $unit = Unit::where('id', $value['sale_unit_id'])->first();
            $qty = (float) $value['quantity'];
            if ($unit && $unit->operator == '/') {
                $needed = $qty / $unit->operator_value;
            } elseif ($unit) {
                $needed = $qty * $unit->operator_value;
            } else {
                $needed = $qty;
            }

            if ($product_warehouse->qte < $needed) {
                $name = !empty($value['name']) ? $value['name'] : ('Product #' . $value['product_id']);
                $have = rtrim(rtrim(number_format((float) $product_warehouse->qte, 3, '.', ''), '0'), '.');
                $want = rtrim(rtrim(number_format($needed, 3, '.', ''), '0'), '.');
                $shortages[] = "{$name}: only {$have} in stock, but the sale needs {$want}.";
            }
        }

        if (count($shortages)) {
            return "Not enough stock to complete this sale:\n" . implode("\n", $shortages)
                . "\nReduce the quantity, or tick \"Don't reduce stock\" for these items.";
        }

        return null;
    }

    //------ Authoritative per-line total (server-side) -----------------------
    // line = qty * (price - disc) for tax-INCLUSIVE, qty * (price - disc) * (1 + tax%)
    // for tax-EXCLUSIVE. Mirrors the sale screens so legitimate totals are unchanged.
    private function recomputeLineTotal($value)
    {
        $price      = (float) ($value['Unit_price'] ?? $value['price'] ?? 0);
        $qty        = (float) ($value['quantity'] ?? 0);
        $taxPct     = (float) ($value['tax_percent'] ?? 0);
        $taxMethod  = (string) ($value['tax_method'] ?? '1');
        $disc       = (float) ($value['discount'] ?? 0);
        $discMethod = (string) ($value['discount_Method'] ?? ($value['discount_method'] ?? '2'));

        $discPerUnit = ($discMethod === '1') ? ($price * $disc / 100) : $disc;
        if ($discPerUnit < 0) $discPerUnit = 0;
        if ($discPerUnit > $price) $discPerUnit = $price;

        $base = $price - $discPerUnit;
        $lineTotal = ($taxMethod === '2') ? ($qty * $base) : ($qty * $base * (1 + $taxPct / 100));
        return round($lineTotal, 2);
    }

    /**
     * Resolve a sale-line's product id for a given company. Products are unique by
     * (company_id, code); independent systems (a desktop install and the cloud) assign
     * different numeric ids to the SAME product, so a sale replayed across systems
     * (desktop→cloud sync) carries the other device's product_id. If it doesn't point at THIS
     * company's product with the line's code, re-resolve by code. Returns the original id
     * unchanged for a normal same-system sale (one cheap early-return lookup) → safe for live.
     */
    private function canonicalProductId($companyId, array $value)
    {
        $pid  = $value['product_id'] ?? null;
        $code = $value['code'] ?? null;
        if (empty($code) || empty($companyId)) {
            return $pid;
        }
        $byId = \App\Models\Product::withoutGlobalScopes()->where('id', $pid)->first();
        if ($byId && (int) $byId->company_id === (int) $companyId && $byId->code === $code) {
            return $pid;
        }
        $byCode = \App\Models\Product::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->whereNull('deleted_at')
            ->value('id');
        return $byCode ?: $pid;
    }

    private function store_sale_details($order, $data, $enforceStock = false)
    {
        $orderDetails = [];
        // Authoritative server-side subtotal (sum of recomputed line totals). Returned
        // so the online path can validate the client's GrandTotal against it.
        $serverLineSum = 0;

        foreach ($data as $key => $value) {

            // Cross-device sync: re-resolve the product id by code when the payload's id is from
            // another device (desktop→cloud). No-op for a same-system sale.
            $value['product_id'] = $this->canonicalProductId($order->company_id, $value);

            $unit = Unit::where('id', $value['sale_unit_id'])
                ->first();
            // SECURITY: a sale line's product MUST belong to the selling company. Blocks
            // a CROSS-TENANT sale from a leaked/crafted cart (the tenant scope already
            // hides foreign products from search — this stops one ever being persisted).
            $prodCompany = \App\Models\Product::withoutGlobalScopes()->where('id', $value['product_id'])->value('company_id');
            if ($prodCompany !== null && (int) $prodCompany !== (int) $order->company_id) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'product' => 'A product in this sale does not belong to your company and cannot be sold.',
                ]);
            }

            // INTEGRITY: recompute the line total from trusted inputs so a tampered
            // or buggy client can't persist an arbitrary amount.
            $lineTotal = $this->recomputeLineTotal($value);
            $serverLineSum += $lineTotal;
            $orderDetails[] = [
                // SaleDetail::insert() (below) is a bulk query-builder insert that bypasses
                // Eloquent model events, so the BelongsToCompany trait never stamps company_id.
                // Stamp it explicitly from the parent sale, otherwise the tenant global scope
                // hides these rows and the sale shows no line items.
                'company_id' => $order->company_id,
                'date' => Carbon::now(),
                'sale_id' => $order->id,
                'sale_unit_id' =>  $value['sale_unit_id'],
                'quantity' => $value['quantity'],
                'product_id' => $value['product_id'],
                'product_variant_id' => $value['product_variant_id'],
                'total' => $lineTotal,
                'price' => $value['Unit_price'],
                'TaxNet' => $value['tax_percent'],
                'tax_method' => $value['tax_method'],
                'discount' => $value['discount'],
                'discount_method' => $value['discount_Method'],
                'imei_number' => $value['imei_number'] ?? null,
                // keep_stock = 1 → cashier ticked "don't reduce stock" for this line;
                // recorded so returns/reports know this line never moved inventory.
                'keep_stock' => !empty($value['keep_stock']) ? 1 : 0,
            ];

            // Lock the stock row inside the transaction so two concurrent POS sales
            // of the same product can't both read the old qty and lose a decrement.
            $product_warehouse = product_warehouse::where('warehouse_id', $order->warehouse_id)
                ->where('product_id', $value['product_id'])
                ->where('product_variant_id', $value['product_variant_id'])
                ->lockForUpdate()
                ->first();

            // Decrement stock whenever the warehouse row exists. A missing unit used to
            // skip the decrement entirely (stock never reduced for products with no
            // sale unit) — now it falls back to a 1:1 reduction so stock is always kept
            // in sync on a completed sale.
            // keep_stock lines are skipped entirely: the cashier explicitly sold this
            // item without touching inventory.
            if ($product_warehouse && empty($value['keep_stock'])) {
                if ($unit && $unit->operator == '/') {
                    $qte_change = $value['quantity'] / $unit->operator_value;
                } elseif ($unit) {
                    $qte_change = $value['quantity'] * $unit->operator_value;
                } else {
                    $qte_change = $value['quantity'];
                }

                // Oversell guard for the ONLINE path (offline replay passes
                // $enforceStock=false so queued sales are never rejected — they are
                // flagged instead). This is the atomic, locked re-check that closes
                // the race window left by the pre-transaction check_stock().
                // Shop setting "Allow Negative Stock / Sales": when ON, skip the oversell guard and
                // let stock go negative; when OFF, behaviour is exactly as before.
                $allowNeg = $this->allowNegativeStock();
                if (!$allowNeg && $enforceStock && ($qte_change - $product_warehouse->qte > 1e-6)) {
                    $pname = !empty($value['name']) ? $value['name'] : ('Product #' . $value['product_id']);
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'stock' => 'Not enough stock for "' . $pname . '" (available ' . $product_warehouse->qte . ').',
                    ]);
                }

                // Floor stock at 0 by default so stock never goes negative. When the shop allows
                // negative sales, DON'T floor — the shortfall is recorded as negative stock.
                $newQte = $product_warehouse->qte - $qte_change;
                $product_warehouse->qte = $allowNeg ? $newQte : max(0, $newQte);
                $product_warehouse->save();
            }
        }

        SaleDetail::insert($orderDetails);

        return $serverLineSum;
    }

    //------------ Check If User Has Permission view All Records --------------\\

    // Applies to any model with a check_record policy (Sale, DraftSale). Users whose
    // role lacks 'record_view' may only touch the records they own.
    private function authorize_record(Request $request, $record)
    {
        $role = Auth::user()->roles()->first();
        $view_records = Role::findOrFail($role->id)->inRole('record_view');

        if (!$view_records) {
            // Check If User->id === record->user_id
            $this->authorizeForUser($request->user('api'), 'check_record', $record);
        }
    }

    //------------ Record the payment (Stripe or cash) & credit the account --------------\\

    private function record_sale_payment(Request $request, $sale)
    {
        $total_paid = $sale->paid_amount + $request['amount'];
        $due = $sale->GrandTotal - $total_paid;

        if ($due === 0.0 || $due < 0.0) {
            $payment_statut = 'paid';
        } else if ($due != $sale->GrandTotal) {
            $payment_statut = 'partial';
        } else if ($due == $sale->GrandTotal) {
            $payment_statut = 'unpaid';
        }

        if ($request['amount'] <= 0) {
            return;
        }

        if ($request->payment['Reglement'] == 'credit card') {
            $stripe_payment = $this->charge_credit_card($request);

            $PaymentSale            = new PaymentSale();
            $PaymentSale->sale_id   = $sale->id;
            $PaymentSale->Ref       = app('App\Http\Controllers\PaymentSalesController')->getNumberOrder();
            $PaymentSale->date      = Carbon::now();
            $PaymentSale->Reglement = $request->payment['Reglement'];
            $PaymentSale->montant   = $request['amount'];
            $PaymentSale->change    = $request['change'];
            $PaymentSale->notes     = $request->payment['notes'];
            $PaymentSale->user_id   = Auth::user()->id;
            $PaymentSale->account_id   = $request->payment['account_id']?$request->payment['account_id']:NULL;

            $PaymentSale->save();

            $this->credit_account($request);

            $sale->update([
                'paid_amount'    => $total_paid,
                'payment_statut' => $payment_statut,
            ]);

            PaymentWithCreditCard::create([
                'customer_stripe_id' => $stripe_payment['customer_stripe_id'],
                'customer_id'        => $request->client_id,
                'payment_id'         => $PaymentSale->id,
                'charge_id'          => $stripe_payment['charge']->id,
            ]);

            // Paying Method Cash
        } else {

            PaymentSale::create([
                'sale_id' => $sale->id,
                'account_id' => $request->payment['account_id']?$request->payment['account_id']:NULL,
                'Ref' => app('App\Http\Controllers\PaymentSalesController')->getNumberOrder(),
                'date' => Carbon::now(),
                'Reglement' => $request->payment['Reglement'],
                'montant' => $request['amount'],
                'change' => $request['change'],
                'notes' => $request->payment['notes'],
                'user_id' => Auth::user()->id,
            ]);

            $this->credit_account($request);

            $sale->update([
                'paid_amount' => $total_paid,
                'payment_statut' => $payment_statut,
            ]);
        }
    }

    //------------ Charge the client's card, reusing the saved Stripe customer when there is one --------------\\

    private function charge_credit_card(Request $request)
    {
        $Client = Client::whereId($request->client_id)->first();
        Stripe\Stripe::setApiKey(config('app.STRIPE_SECRET'));

        // Check if the payment record exists
        $PaymentWithCreditCard = PaymentWithCreditCard::where('customer_id', $request->client_id)->first();
        if (!$PaymentWithCreditCard) {

            // Create a new customer and charge the customer with a new credit card
            $customer = \Stripe\Customer::create([
                'source' => $request->token,
                'email'  => $Client->email,
                'name'   => $Client->name,
            ]);

            // Charge the Customer instead of the card:
            $charge = \Stripe\Charge::create([
                'amount'   => $request['amount'] * 100,
                'currency' => 'usd',
                'customer' => $customer->id,
            ]);
            $customer_stripe_id = $customer->id;

        // Check if the payment record not exists
        } else {

            // Retrieve the customer ID and card ID
            $customer_id = $PaymentWithCreditCard->customer_stripe_id;
            $card_id = $request->card_id;

            // Charge the customer with the new credit card or the selected card
            if ($request->is_new_credit_card || $request->is_new_credit_card == 'true' || $request->is_new_credit_card === 1) {
                // Retrieve the customer
                $customer = \Stripe\Customer::retrieve($customer_id);

                // Create New Source
                $card = \Stripe\Customer::createSource(
                    $customer_id,
                    [
                      'source' => $request->token,
                    ]
                  );

                $charge = \Stripe\Charge::create([
                    'amount'   => $request['amount'] * 100,
                    'currency' => 'usd',
                    'customer' => $customer_id,
                    'source'   => $card->id,
                ]);
                $customer_stripe_id = $customer_id;

            } else {
                $charge = \Stripe\Charge::create([
                    'amount'   => $request['amount'] * 100,
                    'currency' => 'usd',
                    'customer' => $customer_id,
                    'source'   => $card_id,
                ]);
                $customer_stripe_id = $customer_id;
            }
        }

        return [
            'charge'             => $charge,
            'customer_stripe_id' => $customer_stripe_id,
        ];
    }

    //------------ Add the paid amount to the selected account balance --------------\\

    private function credit_account(Request $request)
    {
        $account = Account::where('id', $request->payment['account_id'])->exists();

        if ($account) {
            // Account exists, perform the update
            $account = Account::find($request->payment['account_id']);
            $account->update([
                'balance' => $account->balance + $request['amount'],
            ]);
        }
    }

      //------------- Reference Number Draft -----------\\

      public function getNumberOrderDraft()
      {
  
          $last = DB::table('draft_sales')->tenant()->latest('id')->first();
  
          if ($last) {
              $item = $last->Ref;
              $nwMsg = explode("_", $item);
              $inMsg = $nwMsg[1] + 1;
              $code = $nwMsg[0] . '_' . $inMsg;
          } else {
              $code = \App\Support\Tenant::refPrefix('DR') . '1111';
          }
          return $code;
      }

}
