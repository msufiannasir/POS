<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\LicenseKey;
use Illuminate\Http\Request;

/**
 * Device-facing license endpoints (cloud side).
 *
 * A desktop install calls these authenticating as its baked-in Passport user (CLOUD_SYNC_TOKEN),
 * exactly like sync:push/pull — so the company is resolved from the authenticated user and a shop
 * can only ever touch its OWN keys. The cloud is the authority: it decides unused/active/blocked and
 * binds a key to the first machine fingerprint that activates it (one key = one device).
 *
 * Routes (inside the auth:api group):
 *   POST /api/license/activate {key, fingerprint, hostname}
 *   POST /api/license/check    {fingerprint}
 */
class LicenseController extends Controller
{
    /** Resolve the authenticated shop's company id (null if somehow unauthenticated). */
    private function companyId(Request $request): ?int
    {
        $user = $request->user();
        return $user ? (int) $user->company_id : null;
    }

    /** Is licensing even turned on for this company? (default OFF = back-compat) */
    private function required(int $companyId): bool
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'require_activation')) {
            return false;
        }
        return (bool) Company::withoutGlobalScopes()->where('id', $companyId)->value('require_activation');
    }

    /**
     * Sign the license record the device caches (license.json). The device verifies it with the
     * public key shipped in config/license-public.pem, so editing the file (e.g. blocked -> active)
     * or copying it to another computer (fingerprint mismatch) is detected even fully offline.
     * Returns null when the cloud has no private key (callers treat that as a server error).
     */
    public static function signLicense(int $companyId, LicenseKey $row): ?array
    {
        $path = (string) (env('LICENSE_PRIVATE_KEY_PATH') ?: storage_path('app/license/license-private.pem'));
        $pem = is_file($path) ? (string) file_get_contents($path) : '';
        if ($pem === '') {
            return null;
        }
        $lic = [
            'v'           => 1,
            'company_id'  => $companyId,
            'key'         => (string) $row->key,
            'fingerprint' => (string) $row->device_fingerprint,
            'status'      => (string) $row->status,
            'issued_at'   => now()->toIso8601String(),
        ];
        if (!openssl_sign(\App\Support\DesktopLicense::canonical($lic), $sig, $pem, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        $lic['sig'] = base64_encode($sig);
        return $lic;
    }

    /** JSON response carrying a freshly signed license, or a 500 if this server cannot sign. */
    private function withLicense(int $companyId, LicenseKey $row, array $body)
    {
        $lic = self::signLicense($companyId, $row);
        if ($lic === null) {
            return response()->json(['ok' => false, 'status' => 'error', 'message' => 'The license server is missing its signing key. Contact your administrator.'], 500);
        }
        return response()->json($body + ['license' => $lic]);
    }

    /**
     * Activate a key on this device. Binds the key to this machine's fingerprint the first time;
     * idempotent if re-run on the same machine; rejects a key already bound to a different machine.
     */
    public function activate(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return response()->json(['ok' => false, 'status' => 'error', 'message' => 'Not authenticated.'], 401);
        }

        $key = LicenseKey::normalize($request->input('key'));
        $fingerprint = trim((string) $request->input('fingerprint'));
        $hostname = mb_substr(trim((string) $request->input('hostname')), 0, 190) ?: null;

        if ($key === '' || $fingerprint === '') {
            return response()->json(['ok' => false, 'status' => 'error', 'message' => 'Activation key and device id are required.'], 422);
        }

        // Licensing off for this site → nothing to activate; report OK so the device proceeds.
        if (!$this->required($companyId)) {
            return response()->json(['ok' => true, 'status' => 'active', 'message' => 'Licensing is not required for this site.']);
        }

        $row = LicenseKey::where('company_id', $companyId)->where('key', $key)->first();
        if (!$row) {
            return response()->json(['ok' => false, 'status' => 'invalid', 'message' => 'This activation key is not valid for this site.'], 422);
        }
        if ($row->status === 'blocked') {
            return response()->json(['ok' => false, 'status' => 'blocked', 'message' => 'This activation key has been blocked. Contact your administrator.'], 422);
        }

        // Already bound to a machine?
        if ($row->device_fingerprint) {
            if (hash_equals($row->device_fingerprint, $fingerprint)) {
                // Same machine re-activating — idempotent success + refresh last seen.
                $row->update(['status' => 'active', 'last_seen_at' => now()]);
                return $this->withLicense($companyId, $row, ['ok' => true, 'status' => 'active', 'message' => 'Already activated on this device.']);
            }
            return response()->json([
                'ok' => false, 'status' => 'in_use',
                'message' => 'This key is already in use on another computer. Ask your administrator for a new key for this device.',
            ], 422);
        }

        // First activation — bind to this machine.
        $row->update([
            'status'             => 'active',
            'device_fingerprint' => $fingerprint,
            'device_label'       => $hostname,
            'activated_at'       => now(),
            'last_seen_at'       => now(),
        ]);

        return $this->withLicense($companyId, $row, ['ok' => true, 'status' => 'active', 'message' => 'Device activated.']);
    }

    /**
     * Periodic status check for a device (called on the sync timer). Returns the current status of
     * the key bound to this machine so a super-admin block is picked up within one poll cycle.
     */
    public function check(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return response()->json(['ok' => false, 'status' => 'error'], 401);
        }

        if (!$this->required($companyId)) {
            return response()->json(['ok' => true, 'status' => 'active', 'required' => false]);
        }

        $fingerprint = trim((string) $request->input('fingerprint'));
        if ($fingerprint === '') {
            return response()->json(['ok' => false, 'status' => 'needs_activation', 'required' => true], 200);
        }

        $row = LicenseKey::where('company_id', $companyId)
            ->where('device_fingerprint', $fingerprint)
            ->first();

        if (!$row) {
            return response()->json(['ok' => false, 'status' => 'needs_activation', 'required' => true], 200);
        }

        $row->update(['last_seen_at' => now()]);

        $ok = $row->status === 'active';
        return $this->withLicense($companyId, $row, [
            'ok'       => $ok,
            'status'   => $row->status,          // active | blocked | unused
            'required' => true,
            'message'  => $ok ? null : 'This POS has been deactivated. Contact your administrator.',
        ]);
    }

    /**
     * Install-time PRECHECK (called by the Inno installer over HTTP, authed by the site token).
     * Fingerprint-free: tells the installer whether the key is usable BEFORE it copies files, so it
     * can block a bad key / offline machine up front. The actual device binding happens afterwards
     * via `license:activate` (which uses the app's real fingerprint). Returns 200 with a status the
     * installer branches on; a connection failure (offline) is detected by the installer as no-response.
     */
    public function precheck(Request $request)
    {
        $companyId = $this->companyId($request);
        if (!$companyId) {
            return response()->json(['ok' => false, 'status' => 'error', 'message' => 'Not authenticated.'], 401);
        }
        if (!$this->required($companyId)) {
            return response()->json(['ok' => true, 'status' => 'not_required']);
        }

        $key = LicenseKey::normalize($request->input('key'));
        if ($key === '') {
            return response()->json(['ok' => false, 'status' => 'invalid', 'message' => 'Enter your activation key.']);
        }
        $row = LicenseKey::where('company_id', $companyId)->where('key', $key)->first();
        if (!$row) {
            return response()->json(['ok' => false, 'status' => 'invalid', 'message' => 'This activation key is not valid for this site.']);
        }
        if ($row->status === 'blocked') {
            return response()->json(['ok' => false, 'status' => 'blocked', 'message' => 'This activation key has been blocked. Contact your administrator.']);
        }
        // 'unused' = fresh key; 'active' = already bound to SOME machine — the installer proceeds and the
        // post-copy activate confirms it's THIS machine (idempotent) or rejects it (another computer).
        return response()->json([
            'ok'      => true,
            'status'  => $row->device_fingerprint ? 'active' : 'unused',
            'message' => $row->device_fingerprint ? 'This key is already activated on a computer.' : null,
        ]);
    }

    // ---------------- Desktop-LOCAL endpoints (called by the shop's own SPA) ----------------

    /**
     * The SPA on a desktop install submits the activation key here; the LOCAL server contacts the
     * cloud (DesktopLicense::activate), binds this machine, and caches the result. Desktop-only.
     */
    public function desktopActivate(Request $request)
    {
        if (!\App\Support\DesktopLicense::isDesktop()) {
            return response()->json(['ok' => false, 'message' => 'Activation is only used on a desktop install.'], 400);
        }
        $key = \App\Models\LicenseKey::normalize($request->input('key'));
        if ($key === '') {
            return response()->json(['ok' => false, 'message' => 'Enter your activation key.'], 422);
        }
        $res = \App\Support\DesktopLicense::activate($key);
        $code = ($res['ok'] ?? false) ? 200 : 422;
        return response()->json($res, $code);
    }

    /** The SPA can read the current local license state (sync/status also carries it). */
    public function desktopStatus()
    {
        return response()->json(\App\Support\DesktopLicense::gate());
    }
}
