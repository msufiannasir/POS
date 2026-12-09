<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\MobileDevice;
use App\Models\PairingToken;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Passport\Token;

/**
 * Mobile companion pairing (plan Phase 2).
 *
 *  - pairingTokenForCompany : super-admin mints a short-lived, one-time pairing token for a site.
 *  - pair                   : PUBLIC — the phone exchanges that token for a company-scoped Passport
 *                             token (issued for the shop's owner/service user) + a mobile_devices row.
 *  - me                     : Bearer — the phone confirms who it's paired to (and heartbeats).
 *  - devices / revoke       : super-admin lists / revokes paired phones.
 *
 * Pairing tokens are stored hashed; the raw value only ever lives in the QR. Redemption is public
 * because the phone has no credentials yet — trust is the single-use, expiring token itself.
 */
class MobilePairController extends Controller
{
    private const TOKEN_TTL_MINUTES = 10;

    /** Create + store a one-time pairing token for a company; returns the RAW token (for the QR). */
    private function createPairing(int $companyId, ?string $lanHint, $createdBy, ?string $label = null): string
    {
        $raw = Str::upper(Str::random(40));
        PairingToken::create([
            'company_id'   => $companyId,
            'token_hash'   => PairingToken::hashToken($raw),
            'lan_hint'     => $lanHint,
            'device_label' => $label ? mb_substr(trim($label), 0, 120) : null,
            'created_by'   => $createdBy,
            'expires_at'   => now()->addMinutes(self::TOKEN_TTL_MINUTES),
        ]);
        return $raw;
    }

    /** Super-admin: mint a pairing token for {id}. Returns the RAW token (shown once, in the QR). */
    public function pairingTokenForCompany(Request $request, $id)
    {
        $company = Company::withoutGlobalScopes()->find((int) $id);
        if (!$company) {
            return response()->json(['message' => 'Site not found.'], 404);
        }

        $raw = $this->createPairing($company->id, $request->input('lan_hint'), optional($request->user())->id);

        return response()->json([
            'token'       => $raw,
            'expires_at'  => now()->addMinutes(self::TOKEN_TTL_MINUTES)->toIso8601String(),
            'ttl_minutes' => self::TOKEN_TTL_MINUTES,
        ]);
    }

    /** Shop-facing: an authenticated shop user mints a pairing QR for THEIR OWN shop (plan Phase
     *  3.2 — a desktop install has no super-admin panel). Returns a ready-to-render URL (LAN on
     *  desktop, same-origin on cloud) with the one-time token in the fragment. */
    public function myPairingToken(Request $request)
    {
        // Resolve the shop: a normal user → their own company; a super-admin → the SELECTED site
        // (companyIdForWrite reads the site picked via "Select Site"). Null = super-admin with no
        // site chosen → tell them to pick one (a pairing QR must belong to a specific shop).
        $cid = \App\Support\Tenant::companyIdForWrite(null);
        if (!$cid) {
            return response()->json(['message' => 'Select a site first (use "Select Site" at the top) — a pairing QR connects a phone to one shop.'], 422);
        }
        // The shop names the phone here ("Ali's phone"); that name rides on the pairing token and
        // becomes the device label at pair time, so the phone's bills/sales are tagged with it.
        $raw = $this->createPairing((int) $cid, null, optional($request->user())->id, $request->input('label'));

        return response()->json([
            'token'       => $raw,
            'ttl_minutes' => self::TOKEN_TTL_MINUTES,
            'url'         => \App\Support\LanAddress::mobileUrl($raw),
        ]);
    }

    /** Shop-facing: list this shop's paired phones. */
    public function myDevices(Request $request)
    {
        $cid = (int) \App\Support\Tenant::companyIdForWrite(null);
        $devices = MobileDevice::where('company_id', $cid)
            ->orderByDesc('id')
            ->get(['id', 'device_label', 'device_fingerprint', 'status', 'paired_at', 'last_seen_at']);

        return response()->json(['devices' => $devices]);
    }

    /** Shop-facing: revoke one of this shop's paired phones. */
    public function myRevoke(Request $request, $deviceId)
    {
        $cid = (int) \App\Support\Tenant::companyIdForWrite(null);
        $device = MobileDevice::where('company_id', $cid)->where('id', (int) $deviceId)->first();
        if (!$device) {
            return response()->json(['message' => 'Device not found.'], 404);
        }
        if ($device->oauth_token_id) {
            try { Token::where('id', $device->oauth_token_id)->update(['revoked' => true]); } catch (\Throwable $e) {}
        }
        $device->forceFill(['status' => 'revoked'])->save();

        return response()->json(['status' => true]);
    }

    /** Shop-facing: Mobile Activity monitor — per-device summary + a recent activity feed.
     *  Gated by the `mobile_monitor` feature (super-admin grants it per shop). */
    public function myActivity(Request $request)
    {
        $cid = (int) \App\Support\Tenant::companyIdForWrite(null);
        if (!$cid) return response()->json(['devices' => [], 'feed' => []]);

        $agg = \App\Models\MobileActivity::where('company_id', $cid)
            ->selectRaw("device_id,
                SUM(CASE WHEN type='product_add' THEN 1 ELSE 0 END) AS products,
                SUM(CASE WHEN type='sale' THEN 1 ELSE 0 END) AS sales,
                SUM(CASE WHEN type IN ('scan_add','scan_remove') THEN 1 ELSE 0 END) AS scans,
                SUM(CASE WHEN type='sale' THEN amount ELSE 0 END) AS sale_total")
            ->groupBy('device_id')->get()->keyBy('device_id');

        $devices = \App\Models\MobileDevice::where('company_id', $cid)
            ->orderByDesc('last_seen_at')
            ->get(['id', 'device_label', 'status', 'last_seen_at', 'paired_at'])
            ->map(function ($d) use ($agg) {
                $a = $agg->get($d->id);
                return [
                    'id'           => $d->id,
                    'label'        => $d->device_label ?: 'Phone',
                    'status'       => $d->status,
                    'last_seen_at' => $d->last_seen_at,
                    'products'     => (int) ($a->products ?? 0),
                    'sales'        => (int) ($a->sales ?? 0),
                    'scans'        => (int) ($a->scans ?? 0),
                    'sale_total'   => (float) ($a->sale_total ?? 0),
                ];
            });

        $feed = \App\Models\MobileActivity::where('company_id', $cid)
            ->orderByDesc('id')->limit(200)
            ->get(['id', 'device_label', 'type', 'title', 'detail', 'amount', 'created_at']);

        return response()->json(['devices' => $devices, 'feed' => $feed]);
    }

    /** Shop-facing: DELETE a paired phone's row entirely (also revokes its token). */
    public function myDeleteDevice(Request $request, $deviceId)
    {
        $cid = (int) \App\Support\Tenant::companyIdForWrite(null);
        $device = MobileDevice::where('company_id', $cid)->where('id', (int) $deviceId)->first();
        if (!$device) {
            return response()->json(['message' => 'Device not found.'], 404);
        }
        if ($device->oauth_token_id) {
            try { Token::where('id', $device->oauth_token_id)->update(['revoked' => true]); } catch (\Throwable $e) {}
        }
        $device->delete();

        return response()->json(['status' => true]);
    }

    /** PUBLIC: exchange a pairing token for a company-scoped Passport token. */
    public function pair(Request $request)
    {
        $request->validate([
            'token'              => 'required|string',
            'device_fingerprint' => 'nullable|string|max:128',
            'device_label'       => 'nullable|string|max:120',
        ]);

        $row = PairingToken::where('token_hash', PairingToken::hashToken($request->input('token')))->first();
        if (!$row || !$row->isUsable()) {
            return response()->json(['message' => 'This pairing code is invalid or has expired. Generate a new one.'], 422);
        }

        // Resolve the identity the phone will authenticate as: the company owner, else the first
        // user of that company. Unscoped — there is no authenticated tenant in this public call.
        $company = Company::withoutGlobalScopes()->find($row->company_id);
        $user = null;
        if ($company && $company->owner_user_id) {
            $user = User::withoutGlobalScopes()
                ->where('id', $company->owner_user_id)
                ->where('company_id', $company->id)
                ->first();
        }
        if (!$user) {
            $user = User::withoutGlobalScopes()
                ->where('company_id', $row->company_id)
                ->orderBy('id')
                ->first();
        }
        if (!$user) {
            return response()->json(['message' => 'This site has no user to pair with yet.'], 422);
        }

        // MULTIPLE phones per shop are allowed — each pairs from its own QR and gets its own token,
        // so several staff can scan/sell at once. We only revoke a prior pairing for the SAME physical
        // device (matched by fingerprint), so re-pairing one phone replaces its token without leaving
        // two live tokens for it (the stale-token mix-up that caused phantom 401s). Different phones
        // (different or absent fingerprint) stay paired side by side.
        try {
            $fp = $request->input('device_fingerprint');
            if ($fp) {
                $dups = MobileDevice::where('company_id', $row->company_id)->where('user_id', $user->id)
                    ->where('device_fingerprint', $fp)->where('status', 'active')->get();
                foreach ($dups as $old) {
                    if ($old->oauth_token_id) { Token::where('id', $old->oauth_token_id)->update(['revoked' => true]); }
                    $old->forceFill(['status' => 'revoked'])->save();
                }
            }
        } catch (\Throwable $e) { /* best-effort cleanup */ }

        // The phone's display name = the name the shop typed when generating the QR (rides on the
        // pairing token), falling back to anything the phone itself sent. Used on the token name,
        // the device row, and every bill/sale that phone drives on the till.
        $label = $row->device_label ?: $request->input('device_label');

        // NOTE (hardening, plan Phase 4): the phone currently receives a full-access token for this
        // user. A scoped/dedicated scanner identity is deferred — pairing is revocable here.
        $result = $user->createToken('Mobile Scanner' . ($label ? ': ' . $label : ''));

        $device = MobileDevice::create([
            'company_id'         => $row->company_id,
            'user_id'            => $user->id,
            'device_fingerprint' => $request->input('device_fingerprint'),
            'device_label'       => $label,
            'oauth_token_id'     => $result->token->id,
            'status'             => 'active',
            'paired_at'          => now(),
            'last_seen_at'       => now(),
        ]);

        $row->forceFill(['used_at' => now(), 'used_by_device_id' => $device->id])->save();

        return response()->json([
            'access_token' => $result->accessToken,
            'token_type'   => 'Bearer',
            'device_id'    => $device->id,
            'company'      => ['id' => $company ? $company->id : $row->company_id, 'name' => $company ? $company->name : null],
        ]);
    }

    /** Bearer: who is this phone paired to? Doubles as a heartbeat (updates last_seen_at). */
    public function me(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Not paired.'], 401);
        }

        $company = Company::withoutGlobalScopes()->find($user->company_id);

        // Heartbeat: match this access token to its device row (if any).
        try {
            $tokenId = optional($user->token())->id;
            if ($tokenId) {
                MobileDevice::where('oauth_token_id', $tokenId)
                    ->where('status', 'active')
                    ->update(['last_seen_at' => now()]);
            }
        } catch (\Throwable $e) { /* heartbeat is best-effort */ }

        return response()->json([
            'company' => ['id' => $user->company_id, 'name' => $company ? $company->name : null],
            'user'    => ['id' => $user->id, 'username' => $user->username ?? null],
            // Defaults so the phone can ring up a standalone sale (plan Phase 4) without a picker.
            'default_warehouse_id' => $this->defaultWarehouseId($user->company_id),
            'default_client_id'    => $this->defaultClientId($user->company_id),
            // Payment methods the "Sell here" screen offers (mirrors the web Quick Sale), + whether
            // the shop allows a payment-proof photo (same methods/rule the web uses: non-cash only).
            'pay_methods'    => ['cash', 'easypaisa', 'jazzcash', 'bank', 'raast'],
            'payment_proof'  => $company ? (bool) $company->featureEnabled('payment_proof') : false,
            // Which scanner MODES this shop shows on the phone (super-admin Feature Control; default ON).
            'mobile_send_to_bill' => $company ? (bool) $company->featureEnabled('mobile_send_to_bill') : true,
            'mobile_sell_here'   => $company ? (bool) $company->featureEnabled('mobile_sell_here') : true,
            'mobile_add_product' => $company ? (bool) $company->featureEnabled('mobile_add_product') : true,
            'mobile_scan_bill'   => $company ? (bool) $company->featureEnabled('mobile_scan_bill') : true,
            // Voice assistant on the phone needs BOTH the master feature (backend endpoint) AND the
            // mobile-visibility toggle ON.
            'voice_assistant'    => $company ? (bool) ($company->featureEnabled('voice_assistant') && $company->featureEnabled('mobile_voice_assistant')) : false,
        ]);
    }

    // The request is authenticated as a company user, so ResolveTenant has bound the company and
    // the tenant global scope already limits these to the right shop.
    private function defaultWarehouseId($companyId)
    {
        // Prefer the warehouse that actually holds stock (the shop's first warehouse by id may be
        // an empty/placeholder one), so a standalone phone sale doesn't default to a dead warehouse.
        $stocked = \DB::table('product_warehouse as pw')
            ->join('warehouses as w', 'w.id', '=', 'pw.warehouse_id')
            ->where('w.company_id', $companyId)->whereNull('w.deleted_at')
            ->where('pw.qte', '>', 0)
            ->groupBy('pw.warehouse_id')
            ->orderByRaw('COUNT(*) DESC')
            ->value('pw.warehouse_id');

        return $stocked ?: \App\Models\Warehouse::whereNull('deleted_at')->orderBy('id')->value('id');
    }

    /** Shop's configured default client, else a walk-in, else the first client. */
    private function defaultClientId($companyId)
    {
        $setting = \App\Models\Setting::whereNull('deleted_at')->first();
        if ($setting && $setting->client_id
            && \App\Models\Client::where('id', $setting->client_id)->whereNull('deleted_at')->exists()) {
            return (int) $setting->client_id;
        }
        $walk = \App\Models\Client::whereNull('deleted_at')->where('name', 'like', '%walk%')->value('id');
        return $walk ?: \App\Models\Client::whereNull('deleted_at')->orderBy('id')->value('id');
    }

    /** Super-admin: list a site's paired phones. */
    public function devices(Request $request, $id)
    {
        $devices = MobileDevice::where('company_id', (int) $id)
            ->orderByDesc('id')
            ->get(['id', 'device_label', 'device_fingerprint', 'status', 'paired_at', 'last_seen_at']);

        return response()->json(['devices' => $devices]);
    }

    /** Super-admin: revoke a paired phone (kills its Passport token). */
    public function revoke(Request $request, $id, $deviceId)
    {
        $device = MobileDevice::where('company_id', (int) $id)->where('id', (int) $deviceId)->first();
        if (!$device) {
            return response()->json(['message' => 'Device not found.'], 404);
        }

        if ($device->oauth_token_id) {
            try { Token::where('id', $device->oauth_token_id)->update(['revoked' => true]); } catch (\Throwable $e) {}
        }
        $device->forceFill(['status' => 'revoked'])->save();

        return response()->json(['status' => true]);
    }
}
