<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Phase 4 — per-company branding & storage helpers.
 *
 * All reads go through the tenant-scoped Setting model, so each company gets its
 * OWN logo / company name / invoice prefix / footer automatically. When no tenant
 * is resolved (super-admin / CLI) these fall back to sensible defaults.
 */
class Tenant
{
    /** The current company id, or null (super-admin / not resolved). */
    public static function id()
    {
        return app()->bound('currentCompany') ? app('currentCompany')->id : null;
    }

    /**
     * Ensure a `currentCompany` is bound, deriving it from a warehouse when needed.
     *
     * When the platform super-admin creates a document (sale, return, purchase…) with
     * NO site selected, ResolveTenant binds nothing, so the BelongsToCompany trait
     * leaves company_id NULL — and the record then vanishes the moment a site IS
     * selected (or a normal tenant user views it). Documents are always tied to a
     * warehouse, and every warehouse belongs to a company, so we derive the tenant
     * from the warehouse and bind it for the rest of the request. Mirrors the offline
     * sync fallback already used in PosController.
     *
     * No-op for normal tenant users (currentCompany already bound by ResolveTenant).
     * Returns the resolved company id, or null if it could not be derived.
     */
    public static function ensureBoundFromWarehouse($warehouseId)
    {
        if (app()->bound('currentCompany')) {
            return app('currentCompany')->id;
        }
        if (empty($warehouseId)) {
            return null;
        }
        $wh = \App\Models\Warehouse::find($warehouseId);
        if ($wh && !empty($wh->company_id)) {
            $co = \App\Models\Company::find($wh->company_id);
            if ($co) {
                app()->instance('currentCompany', $co);
                return $co->id;
            }
        }
        return null;
    }

    /**
     * The company_id a WRITE (create/update) is ALLOWED to set.
     *
     * SECURITY (cross-tenant write-injection): a normal tenant user must never be able to
     * choose the company_id. Several controllers historically copied it straight from the
     * request (`'company_id' => $request['company_id']`), which — because the BelongsToCompany
     * trait skips its auto-stamp when company_id is already set — let a tenant inject rows into
     * ANOTHER company. For a tenant user we therefore IGNORE the requested value and force their
     * own company_id. Only the platform super-admin (cross-tenant by design) may set an explicit
     * company_id; when they don't, we fall back to the bound currentCompany.
     *
     * Uses hasUser() (no lazy resolution) to avoid recursing through the User model's own scope.
     *
     * @param  mixed  $requested  the company_id from the request (honoured for super-admin only)
     * @return int|null
     */
    public static function companyIdForWrite($requested = null)
    {
        $u = null;
        foreach (['api', 'web'] as $guard) {
            try {
                $g = auth()->guard($guard);
                if (method_exists($g, 'hasUser') ? $g->hasUser() : false) {
                    $u = $g->user();
                    if ($u) {
                        break;
                    }
                }
            } catch (\Throwable $e) {
                // guard unavailable — try the next.
            }
        }

        // Tenant user: forced to their OWN company; the requested value is ignored.
        if ($u && empty($u->is_super_admin)) {
            return !empty($u->company_id) ? $u->company_id : self::id();
        }

        // Super-admin / CLI: honour an explicit choice, else the bound tenant.
        return ($requested !== null && $requested !== '') ? $requested : self::id();
    }

    /** The current company's settings row (auto-scoped by the Setting global scope). */
    public static function settings()
    {
        return Setting::where('deleted_at', '=', null)->first();
    }

    /**
     * The current company's invoice prefix (e.g. "ZT-"), falling back to $default.
     * Used by the order-number generators so each company has its own numbering.
     */
    public static function invoicePrefix(string $default = 'SL_'): string
    {
        $s = self::settings();
        $prefix = $s && !empty($s->invoice_prefix) ? $s->invoice_prefix : $default;
        return $prefix;
    }

    /**
     * A per-company document reference prefix: <brand><docType>_
     *   - no brand set  (e.g. existing Company #1) -> "PR_", "SL_", "INV/SL_" … (unchanged)
     *   - brand "BRI-"  (a new tenant)             -> "BRI-PR_", "BRI-SL_" …
     * Keeps the document-type marker AND adds per-company branding, while staying
     * backward-compatible so existing refs/increment logic are untouched.
     */
    public static function refPrefix(string $docType): string
    {
        $s = self::settings();
        $brand = ($s && !empty($s->invoice_prefix)) ? $s->invoice_prefix : '';
        return $brand . $docType . '_';
    }

    /** The current company's logo filename (falls back to the default logo). */
    public static function logo(): string
    {
        $s = self::settings();
        return $s && !empty($s->logo) ? $s->logo : 'logo-default.png';
    }

    /**
     * A per-company upload filename: "c{id}_{random}{original}".
     * Embeds the company id so two tenants can never overwrite each other's file
     * and every uploaded file is attributable to a company — WITHOUT changing the
     * flat public/images/... folder, so all existing read paths/views keep working.
     * (Full per-company sub-folders is a larger retrofit — see plan Phase 4.)
     */
    public static function assetName(string $original): string
    {
        $id = self::id() ?? 0;
        // SECURITY: never keep the attacker-controlled filename. Take ONLY a
        // whitelisted image extension and build a fresh random basename. This
        // prevents uploading executable/active content (.php/.phtml/.svg/.html)
        // or path-traversal names into the web-served public/images folder.
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true)) {
            $ext = 'png';
        }
        return 'c' . $id . '_' . rand(11111111, 99999999) . '.' . $ext;
    }

    /**
     * A per-tenant storage path: "companies/{id}/{sub}". Keeps each company's
     * uploads in its own folder so files can't be reached across tenants via a
     * guessable path. Falls back to a shared folder when no tenant is resolved.
     *
     *   Storage::disk('public')->put(Tenant::storagePath('products/x.png'), $data);
     */
    public static function storagePath(string $sub = ''): string
    {
        $id = self::id();
        $base = $id ? "companies/{$id}" : 'shared';
        $sub = ltrim($sub, '/');
        return $sub === '' ? $base : "{$base}/{$sub}";
    }
}
