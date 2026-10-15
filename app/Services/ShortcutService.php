<?php

namespace App\Services;

use App\Models\QuickSaleShortcut;
use App\Models\User;

/**
 * Single source of truth for Quick Sale keyboard-shortcut resolution.
 *
 * Effective order (later wins):
 *     config('shortcuts.defaults')  ->  company overrides  ->  user overrides
 *
 * All reads filter by an explicit company_id (via allCompanies() to bypass the
 * tenant global scope) so the caller always resolves for a specific, trusted
 * company id — never leaking another company's rows.
 */
class ShortcutService
{
    /** System defaults from config/shortcuts.php. */
    public static function defaults(): array
    {
        return (array) config('shortcuts.defaults', []);
    }

    /** Canonical supported action keys. */
    public static function actions(): array
    {
        return (array) config('shortcuts.actions', array_keys(self::defaults()));
    }

    /** Human labels for actions. */
    public static function labels(): array
    {
        return (array) config('shortcuts.labels', []);
    }

    /** Keys that may be bound (normalised). */
    public static function allowedKeys(): array
    {
        return array_map([self::class, 'normalize'], (array) config('shortcuts.allowed_keys', []));
    }

    /** Keys that must never be bound (normalised). */
    public static function reservedKeys(): array
    {
        return array_map([self::class, 'normalize'], (array) config('shortcuts.reserved_keys', []));
    }

    /**
     * config defaults <- company overrides.
     * Used by the company management UI and as the fallback for user resolution.
     */
    public static function resolveForCompany(?int $companyId): array
    {
        $map = self::defaults();
        if (!$companyId) {
            return $map;
        }

        $rows = QuickSaleShortcut::allCompanies()
            ->where('company_id', $companyId)
            ->whereNull('user_id')
            ->get();

        foreach ($rows as $r) {
            if (array_key_exists($r->action, $map)) {
                $map[$r->action] = $r->shortcut;
            }
        }

        return $map;
    }

    /**
     * config defaults <- company overrides <- user overrides.
     * This is the effective configuration Quick Sale consumes for a user.
     */
    public static function resolve(?User $user): array
    {
        if (!$user) {
            return self::defaults();
        }

        $companyId = $user->company_id ? (int) $user->company_id : null;
        $map = self::resolveForCompany($companyId);

        if ($companyId) {
            $rows = QuickSaleShortcut::allCompanies()
                ->where('company_id', $companyId)
                ->where('user_id', $user->id)
                ->get();

            foreach ($rows as $r) {
                if (array_key_exists($r->action, $map)) {
                    $map[$r->action] = $r->shortcut;
                }
            }
        }

        return $map;
    }

    /** Raw override rows for a scope, as [action => shortcut]. */
    public static function companyOverrides(?int $companyId): array
    {
        if (!$companyId) {
            return [];
        }
        return QuickSaleShortcut::allCompanies()
            ->where('company_id', $companyId)
            ->whereNull('user_id')
            ->pluck('shortcut', 'action')
            ->toArray();
    }

    public static function userOverrides(int $companyId, int $userId): array
    {
        return QuickSaleShortcut::allCompanies()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->pluck('shortcut', 'action')
            ->toArray();
    }

    /**
     * Normalise a raw key token to canonical form:
     *   " escape " -> "ESC", "ArrowUp" -> "ARROWUP", "Return"/"Enter" -> "ENTER",
     *   "ctrl + s" -> "CTRL+S".
     */
    public static function normalize(?string $raw): string
    {
        $s = strtoupper(trim((string) $raw));
        $s = str_replace(' ', '', $s);
        $synonyms = [
            'ESCAPE' => 'ESC',
            'RETURN' => 'ENTER',
            'CTRL'   => 'CTRL',
            'CONTROL' => 'CTRL',
        ];
        // apply whole-token synonyms and per-part (for combos)
        $parts = explode('+', $s);
        $parts = array_map(function ($p) use ($synonyms) {
            return $synonyms[$p] ?? $p;
        }, $parts);
        return implode('+', $parts);
    }

    /** Normalise an action token: lowercase + trim (e.g. " Payment " -> "payment"). */
    public static function normalizeAction(?string $raw): string
    {
        return strtolower(trim((string) $raw));
    }

    /** True if the (normalised) action is one we support. */
    public static function isValidAction(string $action): bool
    {
        return in_array($action, self::actions(), true);
    }

    /**
     * Validate a proposed key. Returns an error string, or null if OK.
     */
    public static function keyError(string $normalizedKey): ?string
    {
        if ($normalizedKey === '') {
            return 'Shortcut cannot be empty.';
        }
        if (in_array($normalizedKey, self::reservedKeys(), true)) {
            return "{$normalizedKey} is a reserved browser/system key and cannot be used.";
        }
        if (!in_array($normalizedKey, self::allowedKeys(), true)) {
            return "{$normalizedKey} is not an allowed shortcut key.";
        }
        return null;
    }

    /**
     * Ensure `$key` does not collide with a DIFFERENT action in the effective
     * map of the target scope. Returns an error string, or null if OK.
     *
     * $scope = 'company' -> effective = config <- company
     * $scope = 'user'    -> effective = config <- company <- user
     */
    public static function duplicateError(
        string $scope,
        int $companyId,
        ?int $userId,
        string $action,
        string $key
    ): ?string {
        $effective = $scope === 'user' && $userId
            ? self::resolveForUserId($companyId, $userId)
            : self::resolveForCompany($companyId);

        // Apply the pending change, then look for another action using the same key.
        $effective[$action] = $key;
        foreach ($effective as $act => $k) {
            if ($act !== $action && $k === $key) {
                $label = self::labels()[$act] ?? $act;
                return "{$key} is already assigned to {$label}.";
            }
        }
        return null;
    }

    /** Same as resolve() but by user id + company id (avoids loading a User). */
    public static function resolveForUserId(int $companyId, int $userId): array
    {
        $map = self::resolveForCompany($companyId);
        $rows = QuickSaleShortcut::allCompanies()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->get();
        foreach ($rows as $r) {
            if (array_key_exists($r->action, $map)) {
                $map[$r->action] = $r->shortcut;
            }
        }
        return $map;
    }
}
