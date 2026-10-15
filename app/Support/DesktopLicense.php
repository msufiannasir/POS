<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Per-device license/activation for DESKTOP installs.
 *
 * A desktop install must ACTIVATE once (online) against the cloud, which binds one key to THIS
 * computer's hardware fingerprint (one key = one device). After that the app runs offline
 * indefinitely — there is NO time-based lock. A super-admin BLOCK takes effect the next time the
 * device reaches the cloud (via check()). The authoritative record lives on the cloud; the device
 * keeps a cached copy in %APPDATA%\<InstallDirName>\license.json so it SURVIVES OTA www swaps
 * (same dir family as DesktopMigrator's .migrated_version).
 *
 * Fail-OPEN by design: until the cloud has told this device that licensing is required, the gate
 * allows everything — so existing installs and sites with licensing OFF are never affected. Inert
 * on the cloud (SYNC_ROLE != desktop) and on non-Windows hosts.
 *
 * Tamper resistance: the cached license is SIGNED by the cloud (private key never leaves the server)
 * and verified here with config/license-public.pem on every gate check, together with THIS machine's
 * fingerprint. So editing license.json (blocked -> active), copying the install to another computer,
 * or deleting license.json (the "required" flag is also kept in the local companies table) all lock
 * the POS even fully offline. Honest limit: the customer controls the PC, so someone able to edit the
 * PHP code or the local DB directly can still bypass it — this is not unbreakable DRM.
 */
class DesktopLicense
{
    public static function isDesktop(): bool
    {
        return stripos(PHP_OS, 'WIN') === 0 && (string) env('SYNC_ROLE') === 'desktop';
    }

    /** %APPDATA%\<InstallDirName>\license.json — survives the OTA www swap. */
    public static function stateFile(): ?string
    {
        $appdata = rtrim((string) getenv('APPDATA'), '\\/');
        if ($appdata === '') {
            return null;
        }
        $siteDir = basename(dirname(base_path())); // ...\ElitePOS-<slug>\www -> ElitePOS-<slug>
        $dir = $appdata . DIRECTORY_SEPARATOR . $siteDir;
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir . DIRECTORY_SEPARATOR . 'license.json';
    }

    /** Read the cached license state (or null if never written). */
    public static function state(): ?array
    {
        $f = self::stateFile();
        if ($f === null || !is_file($f)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($f), true);
        return is_array($data) ? $data : null;
    }

    private static function writeState(array $state): void
    {
        $f = self::stateFile();
        if ($f !== null) {
            @file_put_contents($f, json_encode($state, JSON_PRETTY_PRINT), LOCK_EX);
        }
    }

    /**
     * Stable per-machine fingerprint: Windows MachineGuid + C: volume serial, SHA-256.
     * Cached for the request. Falls back gracefully if a probe fails.
     */
    public static function fingerprint(): string
    {
        static $fp = null;
        if ($fp !== null) {
            return $fp;
        }
        // The gate needs this on every request and the probes shell out, so cache it for 10 min. The
        // expiry is absolute, so a copied install re-probes on the new machine and locks.
        try {
            return $fp = Cache::remember('desktop_license_fp', 600, fn () => self::probeFingerprint());
        } catch (\Throwable $e) {
            return $fp = self::probeFingerprint();
        }
    }

    private static function probeFingerprint(): string
    {
        $guid = '';
        $vol  = '';
        try {
            $guid = trim((string) @shell_exec(
                'powershell -NoProfile -NonInteractive -Command "(Get-ItemProperty '
                . "'HKLM:\\SOFTWARE\\Microsoft\\Cryptography' -Name MachineGuid).MachineGuid\" 2>NUL"
            ));
            $raw = (string) @shell_exec('cmd /c vol C: 2>NUL');
            if (preg_match('/([0-9A-Fa-f]{4}-[0-9A-Fa-f]{4})\s*$/m', $raw, $m)) {
                $vol = $m[1];
            }
        } catch (\Throwable $e) {
            // ignore — partial or empty inputs still hash deterministically for this machine
        }

        return hash('sha256', strtoupper($guid) . '|' . strtoupper($vol));
    }

    /** The exact string the cloud signs (LicenseController::signLicense) and this device verifies. */
    public static function canonical(array $lic): string
    {
        return implode('|', [
            $lic['v'] ?? '', $lic['company_id'] ?? '', $lic['key'] ?? '',
            $lic['fingerprint'] ?? '', $lic['status'] ?? '', $lic['issued_at'] ?? '',
        ]);
    }

    /** True only if $lic carries a valid cloud signature AND was issued for THIS computer. */
    public static function verify($lic): bool
    {
        if (!is_array($lic) || empty($lic['sig']) || empty($lic['fingerprint'])) {
            return false;
        }
        $pubPath = config_path('license-public.pem');
        if (!is_file($pubPath)) {
            return false;
        }
        $ok = openssl_verify(self::canonical($lic), (string) base64_decode((string) $lic['sig'], true),
            (string) file_get_contents($pubPath), OPENSSL_ALGO_SHA256) === 1;
        return $ok && hash_equals((string) $lic['fingerprint'], self::fingerprint());
    }

    /**
     * Second copy of the "licensing is required" flag, in the local DB (the shop's own companies
     * row), so deleting license.json can't switch the gate back to fail-open.
     */
    private static function localRequired(): bool
    {
        try {
            return DB::table('companies')->where('require_activation', 1)->exists();
        } catch (\Throwable $e) {
            return false; // DB down, or a pre-licensing schema without the column
        }
    }

    private static function setLocalRequired(bool $required): void
    {
        try {
            // A desktop DB holds only its own company.
            DB::table('companies')->update(['require_activation' => $required ? 1 : 0]);
        } catch (\Throwable $e) {
            // DB down — license.json still carries the flag; the next check retries.
        }
    }

    /** [base_url, token] for the cloud channel (same config sync uses). */
    private static function cloud(): array
    {
        return [rtrim((string) config('sync.base_url'), '/'), (string) config('sync.token')];
    }

    /**
     * Activate a key on this device against the cloud. On success, caches the active state.
     * Returns the cloud's JSON array (['ok'=>bool,'status'=>..,'message'=>..]) or a connection error.
     */
    public static function activate(string $key): array
    {
        [$base, $token] = self::cloud();
        if ($base === '' || $token === '') {
            return ['ok' => false, 'status' => 'error', 'message' => 'This install is not configured for cloud activation.'];
        }

        try {
            $res = Http::withToken($token)->acceptJson()->timeout(20)->post($base . '/api/license/activate', [
                'key'         => $key,
                'fingerprint' => self::fingerprint(),
                'hostname'    => gethostname() ?: null,
            ]);
            $body = $res->json() ?: [];
            if (($body['ok'] ?? false) === true) {
                $lic = $body['license'] ?? null;
                if ($lic === null) {
                    // Licensing not required for this site — nothing to cache.
                    return $body + ['status' => 'active'];
                }
                if (!self::verify($lic)) {
                    return ['ok' => false, 'status' => 'error', 'message' => 'The activation response could not be verified. Contact your administrator.'];
                }
                self::writeState([
                    'required'        => true,
                    'status'          => (string) $lic['status'],
                    'key'             => $key,
                    'fingerprint'     => self::fingerprint(),
                    'license'         => $lic,
                    'activated_at'    => now()->toIso8601String(),
                    'last_checked_at' => now()->toIso8601String(),
                ]);
                self::setLocalRequired(true);
            }
            return $body + ['ok' => $body['ok'] ?? false, 'status' => $body['status'] ?? 'error'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 'offline', 'message' => 'Could not reach the activation server. Check your internet connection and try again.'];
        }
    }

    /**
     * Refresh status from the cloud (called at boot + on the sync timer). Picks up a super-admin
     * block / unblock and whether licensing is required. NEVER locks on a connection failure — an
     * offline device keeps its last-known state (no time limit).
     */
    public static function check(): array
    {
        if (!self::isDesktop()) {
            return ['ok' => true, 'status' => 'active'];
        }
        [$base, $token] = self::cloud();
        if ($base === '' || $token === '') {
            return self::state() ?? ['ok' => true, 'status' => 'active'];
        }

        try {
            $res = Http::withToken($token)->acceptJson()->timeout(12)->post($base . '/api/license/check', [
                'fingerprint' => self::fingerprint(),
            ]);
            if (!$res->successful()) {
                return self::state() ?? ['ok' => true, 'status' => 'active'];
            }
            $body = $res->json() ?: [];
            $required = (bool) ($body['required'] ?? true);
            $status   = (string) ($body['status'] ?? 'needs_activation');

            // Keep only a license the cloud really signed for this machine, so a stale or forged one
            // can't linger.
            $lic = $body['license'] ?? null;
            $prev = self::state() ?? [];
            self::writeState(array_merge($prev, [
                'required'        => $required,
                'status'          => $status,
                'license'         => self::verify($lic) ? $lic : null,
                'last_checked_at' => now()->toIso8601String(),
            ]));
            self::setLocalRequired($required);

            return $body;
        } catch (\Throwable $e) {
            // Offline / unreachable → keep the last-known cached state. No timer lock.
            return self::state() ?? ['ok' => true, 'status' => 'active'];
        }
    }

    /**
     * Refresh from the cloud at most once every $maxAgeSeconds. Called from the sync-status poll
     * (guarded by cloud reachability) so a super-admin block/unblock/activation is picked up within a
     * poll cycle WITHOUT waiting for an app restart. Cheap no-op between refreshes + when offline.
     */
    public static function refreshIfStale(int $maxAgeSeconds = 15): void
    {
        if (!self::isDesktop()) {
            return;
        }
        $state = self::state();
        $last = $state['last_checked_at'] ?? null;
        if ($last) {
            try {
                if (\Illuminate\Support\Carbon::parse($last)->diffInSeconds(now()) < $maxAgeSeconds) {
                    return; // refreshed recently — skip the cloud round-trip
                }
            } catch (\Throwable $e) {
                // unparseable timestamp — fall through and refresh
            }
        }
        self::check();
    }

    /**
     * The gate decision used by the middleware + sync status. Fail-open until the cloud has asserted
     * that licensing is required for this install.
     *
     * @return array{ok:bool, status:string, reason:?string}
     */
    public static function gate(): array
    {
        if (!self::isDesktop()) {
            return ['ok' => true, 'status' => 'active', 'reason' => null];
        }

        $state = self::state();
        // Licensing not required (never told by the cloud, or turned off) → allow (back-compat /
        // default-off). The flag lives in BOTH license.json and the local DB, so deleting the file
        // alone doesn't reopen the gate.
        if (empty($state['required']) && !self::localRequired()) {
            return ['ok' => true, 'status' => 'active', 'reason' => null];
        }

        // Trust ONLY the cloud-signed license, never the plain status field: an edited file fails
        // the signature, a copied one fails the fingerprint.
        $lic = $state['license'] ?? null;
        if (!self::verify($lic)) {
            return ['ok' => false, 'status' => 'needs_activation', 'reason' => 'This computer needs an activation key before you can use the POS. Connect to the internet and enter your key.'];
        }

        $status = (string) $lic['status'];
        if ($status === 'active') {
            return ['ok' => true, 'status' => 'active', 'reason' => null];
        }
        if ($status === 'blocked') {
            return ['ok' => false, 'status' => 'blocked', 'reason' => 'This POS has been deactivated. Contact your administrator.'];
        }
        return ['ok' => false, 'status' => 'needs_activation', 'reason' => 'This computer needs an activation key before you can use the POS.'];
    }
}
