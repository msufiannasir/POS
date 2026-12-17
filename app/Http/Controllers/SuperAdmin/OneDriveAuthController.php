<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\OneDriveConnection;
use App\Support\OneDriveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

/**
 * Super-admin OneDrive connection (central M365 Business account).
 *
 *   GET  /super-admin/onedrive/connect    (web)  -> redirect to Microsoft consent
 *   GET  /super-admin/onedrive/callback   (web)  -> exchange code, store connection
 *   GET  super-admin/onedrive/status      (api)  -> connected?/account/root
 *   POST super-admin/onedrive/disconnect  (api)  -> forget the connection
 *
 * The connect/callback pair runs on the WEB pipeline (session cookie) because it's a browser
 * redirect round-trip; status/disconnect are SPA (api) calls.
 */
class OneDriveAuthController extends Controller
{
    /** Only these keys may ever be written to .env from this panel. */
    private const ALLOWED = [
        'ONEDRIVE_CLIENT_ID', 'ONEDRIVE_CLIENT_SECRET', 'ONEDRIVE_TENANT',
        'ONEDRIVE_REDIRECT_URI', 'BACKUP_ENCRYPTION_KEY',
    ];

    /**
     * Save the Microsoft OneDrive API credentials (Client ID / Secret / Tenant) into .env, then
     * clear the config cache so they load next request. The secret is only overwritten when a new
     * one is typed (so re-saving without re-typing the secret keeps it). A BACKUP_ENCRYPTION_KEY is
     * auto-generated if missing, so encrypted uploads work without an extra manual step. These are
     * GLOBAL (one Techsols account for all shops) even though entered from the Create Site wizard.
     */
    public function saveCredentials(Request $request)
    {
        $request->validate([
            'client_id'     => 'nullable|string|max:200|regex:/^[A-Za-z0-9._\-]*$/',
            'client_secret' => 'nullable|string|max:400',
            'tenant'        => 'nullable|string|max:120|regex:/^[A-Za-z0-9._\-]*$/',
        ]);

        $pairs = [];
        if (trim((string) $request->input('client_id')) !== '')     { $pairs['ONEDRIVE_CLIENT_ID'] = trim((string) $request->input('client_id')); }
        if (trim((string) $request->input('client_secret')) !== '') { $pairs['ONEDRIVE_CLIENT_SECRET'] = trim((string) $request->input('client_secret')); }
        if (trim((string) $request->input('tenant')) !== '')        { $pairs['ONEDRIVE_TENANT'] = trim((string) $request->input('tenant')); }

        // Ensure encryption is possible (decision #3). Generate a strong key once if none exists.
        if ((string) config('onedrive.backup_key') === '' && (string) env('BACKUP_ENCRYPTION_KEY') === '') {
            $pairs['BACKUP_ENCRYPTION_KEY'] = Str::random(48);
        }
        // Keep the redirect URI in .env so it always matches what's registered in Azure.
        if ((string) env('ONEDRIVE_REDIRECT_URI') === '') {
            $pairs['ONEDRIVE_REDIRECT_URI'] = (string) config('onedrive.redirect_uri');
        }

        if (!empty($pairs)) {
            $this->putEnv($pairs);
            try { Artisan::call('config:clear'); } catch (\Throwable $e) { /* loads next boot anyway */ }
            ActivityLog::record('onedrive.credentials', 'Updated Microsoft OneDrive API credentials', 'system', null, true);
        }

        // Report from the just-written values (config() is stale within this request).
        return response()->json($this->statusPayload($pairs));
    }

    /** Redirect the super-admin to Microsoft's consent screen. */
    public function connect(Request $request)
    {
        if (!OneDriveService::isConfigured()) {
            abort(400, 'OneDrive is not configured yet. Set ONEDRIVE_CLIENT_ID / ONEDRIVE_CLIENT_SECRET in the server .env.');
        }
        $state = Str::random(40);
        $request->session()->put('onedrive_oauth_state', $state);
        return redirect()->away(OneDriveService::authUrl($state));
    }

    /** OAuth redirect target: validate state, exchange the code, persist the connection. */
    public function callback(Request $request)
    {
        // Microsoft returns ?error=...&error_description=... on denial/misconfig.
        if ($request->filled('error')) {
            return $this->closeWith('OneDrive connection cancelled: ' . $request->input('error_description', $request->input('error')), false);
        }

        $expected = $request->session()->pull('onedrive_oauth_state');
        if (!$expected || !hash_equals($expected, (string) $request->input('state'))) {
            return $this->closeWith('OneDrive connection failed: security check (state) did not match. Please try again.', false);
        }

        $code = (string) $request->input('code');
        if ($code === '') {
            return $this->closeWith('OneDrive connection failed: no authorization code returned.', false);
        }

        try {
            $conn = OneDriveService::exchangeCode($code, optional($request->user())->id);
            ActivityLog::record('onedrive.connected', 'Connected OneDrive backup account (' . ($conn->account_email ?: 'unknown') . ')', 'system', null, true);
            return $this->closeWith('OneDrive connected successfully' . ($conn->account_email ? ' as ' . $conn->account_email : '') . '.', true);
        } catch (\Throwable $e) {
            return $this->closeWith('OneDrive connection failed: ' . $e->getMessage(), false);
        }
    }

    /** SPA: is OneDrive configured/connected, and as whom. */
    public function status(Request $request)
    {
        return response()->json($this->statusPayload());
    }

    /**
     * Build the status payload. $overrides = env pairs just written this request (config() is stale
     * within the same request after a .env write), so the response reflects the new values at once.
     */
    private function statusPayload(array $overrides = []): array
    {
        $clientId = array_key_exists('ONEDRIVE_CLIENT_ID', $overrides) ? (string) $overrides['ONEDRIVE_CLIENT_ID'] : (string) config('onedrive.client_id');
        $secret   = array_key_exists('ONEDRIVE_CLIENT_SECRET', $overrides) ? (string) $overrides['ONEDRIVE_CLIENT_SECRET'] : (string) config('onedrive.client_secret');
        $tenant   = array_key_exists('ONEDRIVE_TENANT', $overrides) ? (string) $overrides['ONEDRIVE_TENANT'] : (string) config('onedrive.tenant');

        $conn = OneDriveConnection::current();
        return [
            'configured'       => $clientId !== '' && $secret !== '',
            'client_id_masked' => $this->mask($clientId),
            'secret_set'       => $secret !== '',
            'tenant'           => $tenant,
            'redirect_uri'     => (string) config('onedrive.redirect_uri'),
            'connected'        => $conn !== null,
            'account_email'    => $conn->account_email ?? null,
            'root_folder'      => $conn->root_folder ?? (string) config('onedrive.root_folder'),
            'connected_at'     => optional($conn->connected_at ?? null)->toIso8601String(),
            'encryption'       => \App\Support\BackupCrypto::isConfigured() || !empty($overrides),
        ];
    }

    /** Show "abcd12…WXYZ" — never the full value. */
    private function mask(string $v): ?string
    {
        if ($v === '') return null;
        if (strlen($v) <= 10) return str_repeat('•', max(0, strlen($v) - 2)) . substr($v, -2);
        return substr($v, 0, 6) . '…' . substr($v, -4);
    }

    /** Update-or-append only the whitelisted keys in .env (mirrors AiSettingsController). */
    private function putEnv(array $pairs): void
    {
        $path = base_path('.env');
        $content = file_exists($path) ? file_get_contents($path) : '';
        foreach ($pairs as $key => $value) {
            if (!in_array($key, self::ALLOWED, true)) continue;
            $value = (string) $value;
            $line  = $key . '=' . (preg_match('/\s/', $value) ? '"' . $value . '"' : $value);
            $pattern = '/^' . preg_quote($key, '/') . '=.*$/m';
            if (preg_match($pattern, $content)) {
                $content = preg_replace_callback($pattern, fn () => $line, $content);
            } else {
                $content = rtrim($content, "\n") . "\n" . $line . "\n";
            }
        }
        file_put_contents($path, $content);
    }

    /** SPA: forget the connection (the Microsoft side can also be revoked by the account owner). */
    public function disconnect(Request $request)
    {
        OneDriveService::disconnect();
        ActivityLog::record('onedrive.disconnected', 'Disconnected OneDrive backup account', 'system', null, true);
        return response()->json(['success' => true]);
    }

    /**
     * Render a tiny HTML page that shows the result and closes the popup (or links back). The
     * connect flow is typically opened in a popup from the Backup panel; this lets it report back.
     */
    private function closeWith(string $message, bool $ok)
    {
        $color = $ok ? '#17a673' : '#b42318';
        $msg = e($message);
        $html = <<<HTML
<!doctype html><html><head><meta charset="utf-8"><title>OneDrive</title>
<style>body{font-family:system-ui,Segoe UI,Arial,sans-serif;background:#f6f7f9;display:flex;align-items:center;justify-content:center;height:100vh;margin:0}
.card{background:#fff;border:1px solid #eceef2;border-radius:14px;padding:28px 32px;max-width:460px;box-shadow:0 6px 24px rgba(16,24,40,.08);text-align:center}
.dot{width:46px;height:46px;border-radius:50%;background:{$color};color:#fff;font-size:26px;display:flex;align-items:center;justify-content:center;margin:0 auto 14px}
a{color:#2f6bff;text-decoration:none;font-weight:600}</style></head>
<body><div class="card"><div class="dot">{$this->icon($ok)}</div><p style="font-size:15px;color:#1f2733">{$msg}</p>
<p><a href="/app/super-admin/backups" onclick="window.close()">Return to Backups</a></p>
<script>try{if(window.opener){window.opener.postMessage({onedrive:true,ok:{$this->boolJs($ok)}},'*');setTimeout(function(){window.close()},1500);}}catch(e){}</script>
</div></body></html>
HTML;
        return response($html, 200)->header('Content-Type', 'text/html');
    }

    private function icon(bool $ok): string { return $ok ? '✓' : '!'; }
    private function boolJs(bool $ok): string { return $ok ? 'true' : 'false'; }
}
