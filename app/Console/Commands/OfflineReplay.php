<?php

namespace App\Console\Commands;

use App\Http\Controllers\PosController;
use App\Http\Controllers\PurchasesController;
use App\Models\Company;
use App\Models\User;
use App\Support\OfflineSpool;
use Illuminate\Console\Command;
use Illuminate\Http\Request;

/**
 * Drain the server-side offline spool into the live database.
 *
 * For every storage/app/offline_spool/company_<id>.jsonl file, each spooled sale/purchase
 * is pushed through the SAME idempotent path used by /pos/offline_sync
 * (PosController@sync_offline_sales / PurchasesController@sync_offline_purchases). That path
 * dedupes on UNIQUE(company_id, client_uuid), so replaying is safe to run repeatedly and can
 * never create a duplicate. Entries that sync (created OR duplicate) are removed from the
 * file; entries that error are kept for the next run — nothing is ever dropped.
 *
 * Runs automatically after login (AuthController) and on the scheduler, and can be run by
 * hand: `php artisan offline:replay` (optionally `--company=<id>`).
 */
class OfflineReplay extends Command
{
    protected $signature = 'offline:replay {--company= : Only replay this company id}';

    protected $description = 'Replay spooled offline sales/purchases into the live database (DB-down safety net).';

    public function handle()
    {
        $files = OfflineSpool::files();
        if (empty($files)) {
            $this->info('offline:replay — nothing to replay.');
            return 0;
        }

        $onlyCompany = $this->option('company') ? (int) $this->option('company') : null;
        $synced = 0;
        $kept   = 0;

        foreach ($files as $file) {
            $companyId = OfflineSpool::companyIdFromFile($file);
            if ($onlyCompany !== null && $companyId !== $onlyCompany) {
                continue;
            }

            $entries = OfflineSpool::read($file);
            if (empty($entries)) {
                @unlink($file);
                continue;
            }

            $company = Company::find($companyId);
            if (!$company) {
                $this->warn("Company {$companyId} not found — keeping {$file} for later.");
                continue;
            }

            // Bind the tenant so the idempotency check and row stamping are company-scoped
            // (see App\Traits\BelongsToCompany). Always unbind afterwards.
            app()->instance('currentCompany', $company);
            $keptEntries = [];

            try {
                $done = $this->replay($entries); // client_uuid => bool(success)

                foreach ($entries as $e) {
                    $uuid = $e['client_uuid'] ?? ($e['payload']['client_uuid'] ?? null);
                    if ($uuid !== null && !empty($done[$uuid])) {
                        $synced++;
                    } else {
                        $keptEntries[] = $e;
                        $kept++;
                    }
                }
            } catch (\Throwable $ex) {
                // Hard failure (e.g. DB dropped again mid-run) — keep EVERYTHING for retry.
                $this->error("Replay failed for company {$companyId}: " . $ex->getMessage());
                $keptEntries = $entries;
            } finally {
                app()->forgetInstance('currentCompany');
            }

            OfflineSpool::rewrite($file, $keptEntries);
        }

        $this->info("offline:replay — synced {$synced}, kept {$kept} for retry.");
        return 0;
    }

    /**
     * Push a batch of spooled entries through the existing offline-sync controllers.
     *
     * @return array<string,bool> map of client_uuid => synced?
     */
    protected function replay(array $entries): array
    {
        // Split by type; each controller takes its own request key.
        $groups = ['sale' => [], 'purchase' => []];
        foreach ($entries as $e) {
            $type = ($e['type'] ?? 'sale') === 'purchase' ? 'purchase' : 'sale';
            $groups[$type][] = $e;
        }

        $map = [];
        foreach ($groups as $type => $group) {
            if (empty($group)) {
                continue;
            }
            $map += $this->replayGroup($type, $group);
        }
        return $map;
    }

    protected function replayGroup(string $type, array $group): array
    {
        $payloads = [];
        $userId   = null;
        foreach ($group as $e) {
            $p = $e['payload'] ?? [];
            if (empty($p['client_uuid']) && !empty($e['client_uuid'])) {
                $p['client_uuid'] = $e['client_uuid'];
            }
            $payloads[] = $p;
            if (!$userId && !empty($e['user_id'])) {
                $userId = (int) $e['user_id'];
            }
        }

        // The sync controllers authorize + stamp against a real user. Without one we cannot
        // safely persist, so keep the entries (return no successes) for a later run.
        $user = $userId ? User::find($userId) : null;
        if (!$user) {
            return [];
        }

        $req = new Request();
        $req->replace($type === 'purchase' ? ['purchases' => $payloads] : ['sales' => $payloads]);
        $req->setUserResolver(function ($guard = null) use ($user) {
            return $user;
        });

        // The persistence helpers (create_pos_sale, record_sale_payment) read Auth::user()->id
        // directly. In an HTTP sync the request is authenticated; in this CLI replay it is not,
        // so bind the resolved user to the default + api guards for the duration of the call.
        \Illuminate\Support\Facades\Auth::setUser($user);
        \Illuminate\Support\Facades\Auth::guard('api')->setUser($user);

        $response = $type === 'purchase'
            ? app(PurchasesController::class)->sync_offline_purchases($req)
            : app(PosController::class)->sync_offline_sales($req);

        $data = json_decode($response->getContent(), true);
        $map  = [];
        foreach (($data['results'] ?? []) as $r) {
            if (!empty($r['client_uuid'])) {
                $map[$r['client_uuid']] = in_array(($r['status'] ?? ''), ['created', 'duplicate'], true);
            }
        }
        return $map;
    }
}
