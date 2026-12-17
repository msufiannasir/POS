<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Support\BackupCrypto;
use App\Support\BackupEngine;
use App\Support\OneDriveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Super-admin Backup Management (SaaS command center, Phase 2).
 *
 * Reads the `company_backups` health ledger (written by BackupEngine::run wherever it runs) and
 * lets the super-admin: see each shop's last backup + health, run a backup on demand, download a
 * backup file, and set a shop's backup policy (mode / OneDrive folder).
 *
 * NOTE: automatic daily backups run on each shop's DESKTOP (that's where the data lives); the
 * desktop reports its runs up via sync. A cloud "Backup now" dumps whatever DB the cloud serves
 * and is mainly for the cloud-hosted shops / platform DB.
 */
class BackupController extends Controller
{
    /** Per-shop backup health + recent history for the panel. */
    public function index(Request $request)
    {
        $companies = Company::withoutGlobalScopes()->whereNull('deleted_at')
            ->get(['id', 'name', 'plan', 'backup_mode', 'onedrive_folder']);

        // Last backup per company (health) + a short recent list.
        $rows = $companies->map(function (Company $c) {
            $last = DB::table('company_backups')->where('company_id', $c->id)
                ->orderByDesc('id')->first();
            $meta = $c->planMeta();
            return [
                'id'              => $c->id,
                'name'            => $c->name,
                'plan'            => $c->plan ?: 'basic',
                'backup_mode'     => $c->backup_mode ?: ($meta['backup_mode'] ?? 'local_manual'),
                'onedrive_folder' => $c->onedrive_folder,
                'auto_backup'     => (bool) ($meta['daily_local_backup'] ?? false),
                'cloud_backup'    => (bool) ($meta['cloud_backup'] ?? false),
                'retention_days'  => $meta['cloud_retention_days'] ?? null,
                'health'          => $last ? $last->status : 'none',
                'last_backup_at'  => $last->finished_at ?? null,
                'last_size_mb'    => $last->size_mb ?? null,
                'last_error'      => $last->error ?? null,
            ];
        });

        return response()->json(['companies' => $rows]);
    }

    /** Recent backup history for one shop. */
    public function history($id)
    {
        $rows = DB::table('company_backups')->where('company_id', $id)
            ->orderByDesc('id')->limit(50)
            ->get(['id', 'kind', 'status', 'size_mb', 'filename', 'error', 'finished_at']);
        return response()->json(['backups' => $rows]);
    }

    /** Super-admin "Backup now" — force a backup for this shop regardless of plan policy. */
    public function runNow(Request $request, $id)
    {
        $company = Company::withoutGlobalScopes()->findOrFail($id);
        $dest    = $request->input('destination', 'hosting'); // 'hosting' | 'local'

        // DOWNLOAD TO THE ADMIN'S COMPUTER: stream the shop's SQL dump straight to the browser;
        // nothing is kept on the server. Pure-PHP export so it works on Hostinger (no exec).
        if ($dest === 'local') {
            try {
                $sql   = \App\Support\CompanyBackup::sql((int) $company->id);
                $fname = 'backup-' . ($company->slug ?: ('company-' . $company->id)) . '-' . now()->format('Y-m-d_His') . '.sql';
                BackupEngine::recordResult((int) $company->id, 'download', [
                    'status' => 'ok', 'size_mb' => max(1, (int) ceil(strlen($sql) / (1024 * 1024))), 'file' => $fname,
                ]);
                return response($sql, 200, [
                    'Content-Type'        => 'application/sql',
                    'Content-Disposition' => 'attachment; filename="' . $fname . '"',
                ]);
            } catch (\Throwable $e) {
                BackupEngine::recordResult((int) $company->id, 'download', ['status' => 'error', 'reason' => $e->getMessage()]);
                return response()->json(['success' => false, 'message' => 'Backup failed: ' . $e->getMessage()], 500);
            }
        }

        // SAVE ON HOSTING: write the .sql onto the server (re-downloadable later from the ledger).
        // On a real DESKTOP install the mysqldump engine still runs (exec works there); on the
        // cloud we use the pure-PHP per-shop exporter.
        try {
            if (\App\Support\DesktopLicense::isDesktop()) {
                $result = BackupEngine::run((int) $company->id, true); // force=true (whole local DB)
                $ok     = ($result['status'] ?? '') === 'ok';
            } else {
                $info = \App\Support\CompanyBackup::toFile((int) $company->id);
                BackupEngine::recordResult((int) $company->id, 'hosting', [
                    'status' => 'ok', 'size_mb' => $info['size_mb'], 'file' => $info['filename'], 'local' => $info['path'],
                ]);
                $ok = true;
            }
        } catch (\Throwable $e) {
            BackupEngine::recordResult((int) $company->id, 'hosting', ['status' => 'error', 'reason' => $e->getMessage()]);
            $ok = false; $result = ['status' => 'error', 'reason' => $e->getMessage()];
        }

        $last = DB::table('company_backups')->where('company_id', $company->id)->orderByDesc('id')->first();
        return response()->json([
            'success' => $ok,
            'result'  => $result ?? ['status' => $ok ? 'ok' : 'error'],
            'last'    => $last,
        ]);
    }

    /** Download a backup file (super-admin only; path must be inside the backups dir). */
    public function download($backupId)
    {
        $row = DB::table('company_backups')->where('id', $backupId)->first();
        if (!$row || !$row->path) {
            return response()->json(['message' => 'Backup not found.'], 404);
        }
        // Guard: only allow files physically inside storage/app/backups.
        $base = realpath(storage_path(BackupEngine::LOCAL_DIR));
        $real = realpath($row->path);
        if (!$real || !$base || strpos($real, $base) !== 0 || !is_file($real)) {
            return response()->json(['message' => 'Backup file is no longer available.'], 404);
        }
        return response()->download($real, $row->filename ?: basename($real));
    }

    /** Set a shop's backup policy: mode + OneDrive folder. */
    public function setPolicy(Request $request, $id)
    {
        $data = $request->validate([
            'backup_mode'     => 'nullable|string|max:32',
            'onedrive_folder' => 'nullable|string|max:512',
        ]);
        $company = Company::withoutGlobalScopes()->findOrFail($id);
        $company->fill($data)->save();

        \App\Models\ActivityLog::record(
            'company.backup_policy',
            'Updated backup policy for ' . $company->name,
            'company', $company->id, true
        );

        return response()->json(['success' => true]);
    }

    /**
     * ADDITIVE: back up a shop and upload the ENCRYPTED copy to OneDrive. Does not touch the
     * existing local/hosting/download flows. Fails loudly only if OneDrive isn't ready; a
     * successful run writes a `kind='onedrive'` row to the same health ledger the panel reads.
     *
     * Order: make the backup locally in memory -> encrypt -> upload -> prune -> record. The source
     * export is the same pure-PHP per-shop dump the cloud already uses, so no new dump logic.
     */
    public function runOneDrive(Request $request, $id)
    {
        $company = Company::withoutGlobalScopes()->findOrFail($id);

        if (!OneDriveService::isConnected()) {
            return response()->json(['success' => false, 'message' => 'OneDrive is not connected. Connect it in the Backup panel first.'], 400);
        }
        if (!BackupCrypto::isConfigured()) {
            return response()->json(['success' => false, 'message' => 'BACKUP_ENCRYPTION_KEY is not set — refusing to upload an unencrypted backup.'], 400);
        }

        $folder = $company->onedrive_folder ?: ($company->slug ?: ('company-' . $company->id));
        $name   = 'backup-' . ($company->slug ?: ('company-' . $company->id)) . '-' . now()->format('Y-m-d_His') . '.sql.enc';

        try {
            $sql     = \App\Support\CompanyBackup::sql((int) $company->id); // existing exporter
            $enc     = BackupCrypto::encrypt($sql);
            $item    = OneDriveService::uploadBackup($enc, $folder, $name);
            OneDriveService::prune($folder, (int) config('onedrive.retention', 14));

            BackupEngine::recordResult((int) $company->id, 'onedrive', [
                'status'  => 'ok',
                'size_mb' => max(1, (int) ceil(strlen($enc) / (1024 * 1024))),
                'file'    => $name,
                'remote'  => $item['webUrl'] ?? ($item['id'] ?? null),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Encrypted backup uploaded to OneDrive (' . $folder . '/' . $name . ').',
                'file'    => $name,
            ]);
        } catch (\Throwable $e) {
            BackupEngine::recordResult((int) $company->id, 'onedrive', ['status' => 'error', 'reason' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'OneDrive backup failed: ' . $e->getMessage()], 500);
        }
    }
}
