<?php

namespace App\Support;

use App\Models\OneDriveConnection;
use Illuminate\Support\Facades\Http;

/**
 * Microsoft Graph client for the central OneDrive backup account.
 *
 * Responsibilities:
 *   - OAuth: build the consent URL, exchange the code for tokens, store the connection.
 *   - Keep a valid access token (auto-refresh via the stored refresh_token).
 *   - Upload a backup to a per-shop folder (simple PUT, or a resumable chunked session for
 *     large files), and prune old backups (retention).
 *
 * Delegated flow against the connected user's own drive (/me/drive) — correct for a single
 * central M365 Business account. Nothing here touches the existing backup system; callers invoke
 * uploadBackup() AFTER a backup file has already been produced by CompanyBackup.
 */
class OneDriveService
{
    /** ~4 MB — Graph's threshold for needing an upload session. We chunk above this. */
    private const SIMPLE_MAX = 4 * 1024 * 1024;

    /** Chunk size for sessions: must be a multiple of 320 KiB. 10 MiB is a safe, fast default. */
    private const CHUNK = 10 * 1024 * 1024;

    // ---- configuration helpers ------------------------------------------------------------

    public static function isConfigured(): bool
    {
        return (string) config('onedrive.client_id') !== '' && (string) config('onedrive.client_secret') !== '';
    }

    public static function isConnected(): bool
    {
        return self::isConfigured() && OneDriveConnection::current() !== null;
    }

    private static function tenant(): string
    {
        return (string) (config('onedrive.tenant') ?: 'common');
    }

    private static function tokenUrl(): string
    {
        return rtrim((string) config('onedrive.login_base'), '/') . '/' . self::tenant() . '/oauth2/v2.0/token';
    }

    private static function authorizeUrl(): string
    {
        return rtrim((string) config('onedrive.login_base'), '/') . '/' . self::tenant() . '/oauth2/v2.0/authorize';
    }

    private static function graph(): string
    {
        return rtrim((string) config('onedrive.graph_base'), '/');
    }

    // ---- OAuth ----------------------------------------------------------------------------

    /** Consent URL to send the super-admin to. `state` guards against CSRF on the callback. */
    public static function authUrl(string $state): string
    {
        $params = http_build_query([
            'client_id'     => (string) config('onedrive.client_id'),
            'response_type' => 'code',
            'redirect_uri'  => (string) config('onedrive.redirect_uri'),
            'response_mode' => 'query',
            'scope'         => implode(' ', (array) config('onedrive.scopes')),
            'state'         => $state,
            'prompt'        => 'select_account',
        ]);
        return self::authorizeUrl() . '?' . $params;
    }

    /** Exchange the authorization code for tokens and persist the connection. Returns the model. */
    public static function exchangeCode(string $code, ?int $byUserId = null): OneDriveConnection
    {
        $resp = Http::asForm()->post(self::tokenUrl(), [
            'client_id'     => (string) config('onedrive.client_id'),
            'client_secret' => (string) config('onedrive.client_secret'),
            'redirect_uri'  => (string) config('onedrive.redirect_uri'),
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'scope'         => implode(' ', (array) config('onedrive.scopes')),
        ]);
        if (!$resp->successful()) {
            throw new \RuntimeException('Token exchange failed: ' . $resp->body());
        }
        $t = $resp->json();

        // Replace any prior connection (single central account).
        OneDriveConnection::query()->delete();
        $conn = new OneDriveConnection();
        $conn->access_token  = $t['access_token'] ?? null;
        $conn->refresh_token = $t['refresh_token'] ?? null;
        $conn->expires_at    = now()->addSeconds((int) ($t['expires_in'] ?? 3600) - 60);
        $conn->root_folder   = (string) config('onedrive.root_folder');
        $conn->connected_by  = $byUserId;
        $conn->connected_at  = now();
        $conn->save();

        // Enrich with account email + drive id (best-effort; connection still valid without them).
        try {
            $me = Http::withToken($conn->access_token)->get(self::graph() . '/me')->json();
            $conn->account_email = $me['mail'] ?? $me['userPrincipalName'] ?? null;
            $drive = Http::withToken($conn->access_token)->get(self::graph() . '/me/drive')->json();
            $conn->drive_id = $drive['id'] ?? null;
            $conn->save();
        } catch (\Throwable $e) {
            // non-fatal
        }

        return $conn;
    }

    /** A valid access token, refreshing via the refresh_token when the current one is near expiry. */
    public static function freshToken(): string
    {
        $conn = OneDriveConnection::current();
        if (!$conn || !$conn->refresh_token) {
            throw new \RuntimeException('OneDrive is not connected.');
        }
        if ($conn->access_token && $conn->expires_at && $conn->expires_at->isFuture()) {
            return $conn->access_token;
        }

        $resp = Http::asForm()->post(self::tokenUrl(), [
            'client_id'     => (string) config('onedrive.client_id'),
            'client_secret' => (string) config('onedrive.client_secret'),
            'redirect_uri'  => (string) config('onedrive.redirect_uri'),
            'grant_type'    => 'refresh_token',
            'refresh_token' => $conn->refresh_token,
            'scope'         => implode(' ', (array) config('onedrive.scopes')),
        ]);
        if (!$resp->successful()) {
            throw new \RuntimeException('Token refresh failed (reconnect may be needed): ' . $resp->body());
        }
        $t = $resp->json();
        $conn->access_token  = $t['access_token'] ?? $conn->access_token;
        $conn->expires_at    = now()->addSeconds((int) ($t['expires_in'] ?? 3600) - 60);
        if (!empty($t['refresh_token'])) {
            $conn->refresh_token = $t['refresh_token']; // Graph may rotate it
        }
        $conn->save();

        return $conn->access_token;
    }

    public static function disconnect(): void
    {
        OneDriveConnection::query()->delete();
    }

    // ---- upload ---------------------------------------------------------------------------

    /**
     * Upload backup CONTENT (already encrypted by the caller) to <root>/<shopFolder>/<name>.
     * Picks a simple PUT or a resumable chunked session by size. Returns Graph item metadata.
     */
    public static function uploadBackup(string $content, string $shopFolder, string $name): array
    {
        $root = trim((string) (OneDriveConnection::current()->root_folder ?? config('onedrive.root_folder')), '/');
        $path = trim($root . '/' . trim($shopFolder, '/') . '/' . $name, '/');

        return strlen($content) <= self::SIMPLE_MAX
            ? self::putSimple($path, $content)
            : self::putChunked($path, $content);
    }

    /** URL-encode each path segment but keep the slashes between them. */
    private static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private static function putSimple(string $path, string $content): array
    {
        $url  = self::graph() . '/me/drive/root:/' . self::encodePath($path) . ':/content';
        $resp = Http::withToken(self::freshToken())
            ->withBody($content, 'application/octet-stream')
            ->put($url);
        if (!$resp->successful()) {
            throw new \RuntimeException('OneDrive upload failed: ' . $resp->body());
        }
        return $resp->json();
    }

    private static function putChunked(string $path, string $content): array
    {
        // 1) create an upload session
        $sessUrl = self::graph() . '/me/drive/root:/' . self::encodePath($path) . ':/createUploadSession';
        $sess = Http::withToken(self::freshToken())->post($sessUrl, [
            'item' => ['@microsoft.graph.conflictBehavior' => 'replace'],
        ]);
        if (!$sess->successful()) {
            throw new \RuntimeException('Could not start OneDrive upload session: ' . $sess->body());
        }
        $uploadUrl = $sess->json()['uploadUrl'] ?? '';
        if ($uploadUrl === '') {
            throw new \RuntimeException('OneDrive upload session returned no uploadUrl.');
        }

        // 2) PUT the content in chunks (the session URL is pre-authenticated — no bearer header)
        $total = strlen($content);
        $offset = 0;
        $last = null;
        while ($offset < $total) {
            $chunk = substr($content, $offset, self::CHUNK);
            $end   = $offset + strlen($chunk) - 1;
            $resp  = Http::withHeaders([
                'Content-Length' => (string) strlen($chunk),
                'Content-Range'  => "bytes {$offset}-{$end}/{$total}",
            ])->withBody($chunk, 'application/octet-stream')->put($uploadUrl);
            // 202 = more chunks expected; 200/201 = done.
            if (!in_array($resp->status(), [200, 201, 202], true)) {
                throw new \RuntimeException("OneDrive chunk upload failed at {$offset}: " . $resp->body());
            }
            $last = $resp;
            $offset = $end + 1;
        }
        return $last ? (array) $last->json() : [];
    }

    /**
     * Keep only the newest $keep items in a shop's backup folder. Best-effort; never throws into
     * the caller (a prune failure must not fail the backup itself).
     */
    public static function prune(string $shopFolder, int $keep): void
    {
        try {
            $root = trim((string) (OneDriveConnection::current()->root_folder ?? config('onedrive.root_folder')), '/');
            $path = trim($root . '/' . trim($shopFolder, '/'), '/');
            $url  = self::graph() . '/me/drive/root:/' . self::encodePath($path)
                . ':/children?$orderby=createdDateTime desc&$select=id,name,createdDateTime';
            $resp = Http::withToken(self::freshToken())->get($url);
            if (!$resp->successful()) {
                return;
            }
            $items = $resp->json()['value'] ?? [];
            foreach (array_slice($items, max(0, $keep)) as $item) {
                if (!empty($item['id'])) {
                    Http::withToken(self::freshToken())->delete(self::graph() . '/me/drive/items/' . $item['id']);
                }
            }
        } catch (\Throwable $e) {
            // swallow — retention is nice-to-have, not critical
        }
    }
}
