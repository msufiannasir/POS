<?php

namespace App\Support;

use App\Models\Company;
use App\Models\SyncOutbox;
use App\Models\User;

/**
 * Health check for a DESKTOP install's CLOUD_SYNC_TOKEN.
 *
 * A desktop install pushes its sales to the cloud authenticating as the Passport user
 * baked into its .env (CLOUD_SYNC_TOKEN). If that token belongs to the WRONG user (e.g.
 * a reinstall / direct-seed stranded another site's token — the recurring "crossed token"
 * bug) every push authenticates as the wrong company, the cloud rejects each sale with
 * "a product in this sale does not belong to your company", and the rows burn through
 * their retry budget and die as `failed` → the UI shows a dead "Sync error".
 *
 * This verifies, WITHOUT contacting the cloud, that the token's subject (`sub`) is a user
 * who exists in THIS install and belongs to THIS install's company. The token's JWT claims
 * are only *read* (base64url-decoded), never signature-verified — we trust our own .env and
 * only need the claims to compare them against the local identity.
 *
 * No-op on the cloud (role !== desktop) → health() reports ok with reason null.
 */
class SyncToken
{
    /** Decode (do NOT verify) the claims of a JWT. Returns null if unparseable. */
    public static function claims(?string $jwt): ?array
    {
        $parts = explode('.', (string) $jwt);
        if (count($parts) < 2) {
            return null;
        }
        $payload = strtr($parts[1], '-_', '+/');
        if ($pad = strlen($payload) % 4) {
            $payload .= str_repeat('=', 4 - $pad);
        }
        $json = base64_decode($payload, true);
        if ($json === false) {
            return null;
        }
        $data = json_decode($json, true);

        return is_array($data) ? $data : null;
    }

    /**
     * Assess the configured sync token against the local identity.
     *
     * @return array{ok:bool, reason:?string, sub:?int, token_company:?int, expected_company:?int}
     */
    public static function health(): array
    {
        $base = ['ok' => true, 'reason' => null, 'sub' => null, 'token_company' => null, 'expected_company' => null];

        // Only meaningful on a desktop install — the cloud never carries a sync token.
        if (config('sync.role') !== 'desktop') {
            return $base;
        }

        $token = (string) config('sync.token');
        if ($token === '') {
            return ['ok' => false, 'reason' => 'No cloud sync token is configured for this install.'] + $base;
        }

        $claims = self::claims($token);
        if ($claims === null || !isset($claims['sub'])) {
            return ['ok' => false, 'reason' => 'The cloud sync token could not be read (malformed).'] + $base;
        }

        $sub = (int) $claims['sub'];
        $base['sub'] = $sub;

        // Expired tokens will never authenticate — flag before we even look at identity.
        if (isset($claims['exp']) && (int) $claims['exp'] > 0 && (int) $claims['exp'] < time()) {
            return ['ok' => false, 'reason' => 'The cloud sync token has expired — re-download this site\'s Data pack.'] + $base;
        }

        // This install is single-company (one PC = one site); its company owns all local data.
        $expected = Company::query()->orderBy('id')->value('id');
        $base['expected_company'] = $expected !== null ? (int) $expected : null;

        // The token's user must exist locally. BelongsToCompany scopes User, and there is no
        // authenticated user in a CLI/startup context, so bypass global scopes for this lookup.
        $user = User::withoutGlobalScopes()->find($sub);
        if ($user === null) {
            return ['ok' => false, 'reason' => "The cloud sync token is for user #{$sub}, who does not exist in this install — it belongs to a different site."] + $base;
        }

        $base['token_company'] = (int) $user->company_id;

        if ($base['expected_company'] !== null && (int) $user->company_id !== $base['expected_company']) {
            return [
                'ok'     => false,
                'reason' => "The cloud sync token belongs to company #{$user->company_id}, but this install is company #{$base['expected_company']} — it is the wrong site's token.",
            ] + $base;
        }

        return $base; // ok
    }

    /**
     * When the token is healthy again, revive outbox rows that previously died as `failed`
     * ONLY because of a crossed-token company mismatch, so they re-push automatically without
     * a manual reset. Returns the number of rows revived. Safe to call repeatedly.
     */
    public static function reviveCrossedTokenFailures(): int
    {
        if (config('sync.role') !== 'desktop') {
            return 0;
        }

        try {
            return SyncOutbox::where('status', 'failed')
                ->where('last_error', 'like', '%does not belong to your company%')
                ->update(['status' => 'pending', 'attempts' => 0, 'last_error' => null]);
        } catch (\Throwable $e) {
            return 0; // sync_outbox not migrated yet — nothing to revive.
        }
    }
}
