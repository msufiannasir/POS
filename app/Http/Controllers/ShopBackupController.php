<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * Shop-side MANUAL backup: the shop owner/admin downloads a backup of THEIR OWN shop's data as a
 * .sql file, straight to their computer. Available on every plan (even Basic = "manual local
 * backups"). Reuses App\Support\CompanyBackup (pure-PHP per-shop export — works on Hostinger).
 *
 * Gated to admins (the 'permissions_view' ability — the roles/permissions manager) so a cashier
 * can't export the whole database.
 */
class ShopBackupController extends Controller
{
    public function download(Request $request)
    {
        $user = $request->user('api');
        $cid  = $user ? $user->company_id : null;

        if (!$cid) {
            return response()->json(['message' => 'Backup is only available for a shop account.'], 403);
        }

        // Admin-only: must hold the roles/permissions admin ability. Null-safe for a user with no role.
        $perms = optional(optional($user->roles()->with('permissions')->first())->permissions)
            ->pluck('name') ?? collect();
        if (!$perms->contains('permissions_view')) {
            return response()->json(['message' => 'Only an administrator can download a backup.'], 403);
        }

        try {
            $sql  = \App\Support\CompanyBackup::sql((int) $cid);
            $name = 'backup-' . now()->format('Y-m-d_His') . '.sql';
            return response($sql, 200, [
                'Content-Type'        => 'application/sql',
                'Content-Disposition' => 'attachment; filename="' . $name . '"',
            ]);
        } catch (\Throwable $e) {
            \Log::warning('shop backup failed (company ' . $cid . '): ' . $e->getMessage());
            return response()->json(['message' => 'Could not create the backup. Please try again.'], 500);
        }
    }
}
