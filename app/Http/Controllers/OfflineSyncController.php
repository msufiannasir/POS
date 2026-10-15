<?php

namespace App\Http\Controllers;

use App\Support\OfflineEntities;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Generic offline replay — one endpoint for EVERY offline transaction type.
 *
 * The device queues ops as {client_uuid, entity, op, payload}. On reconnect it POSTs a batch
 * here; each op is deduped via offline_op_log (per-tenant: company_id + client_uuid) and applied by
 * calling the entity's existing store() controller (see App\Support\OfflineEntities), inside a
 * transaction, then logged. Idempotent by construction — replaying a batch never double-applies.
 *
 * Mirrors PosController@sync_offline_sales, generalised across entities.
 */
class OfflineSyncController extends BaseController
{
    // Resolve + bind the tenant from the ops' warehouse when no site is selected (super-admin).
    // Mirrors how offline SALES bind their company from the warehouse. Returns the company id and
    // binds it as currentCompany (so the dedup scope AND the replayed store() stamp the right
    // company_id), or null when the batch carries no warehouse or spans more than one company
    // (in which case sync_ops keeps its "select a site first" refusal — no cross-tenant guess).
    private function bindCompanyFromOpsWarehouse(array $ops)
    {
        $whByCompany = [];
        foreach ($ops as $op) {
            $payload = isset($op['payload']) ? (array) $op['payload'] : [];
            $wid     = isset($payload['warehouse_id']) ? $payload['warehouse_id'] : null;
            if (empty($wid)) {
                continue;
            }
            $wh = \App\Models\Warehouse::find($wid);
            if ($wh && !empty($wh->company_id)) {
                $whByCompany[$wh->company_id] = $wid;
            }
        }
        if (count($whByCompany) !== 1) {
            return null; // nothing to bind, or a mixed-company batch → leave it refused
        }
        // ensureBoundFromWarehouse re-checks the warehouse server-side and binds currentCompany.
        return \App\Support\Tenant::ensureBoundFromWarehouse(reset($whByCompany));
    }

    public function sync_ops(Request $request)
    {
        $user      = $request->user('api') ?: Auth::user();
        $ops       = (array) $request['ops'];
        $companyId = app()->bound('currentCompany') ? app('currentCompany')->id : ($user->company_id ?? null);
        $results   = [];

        // No resolvable tenant (super-admin with no site selected). Before refusing, bind the
        // tenant from the ops' warehouse — the SAME secure warehouse->company resolution offline
        // SALES use (Tenant::ensureBoundFromWarehouse resolves the company from the warehouse ROW,
        // never a client value, and binds it). This lets a super-admin's offline quotations /
        // adjustments / etc. sync automatically instead of stalling forever "Waiting". Regular
        // tenant users never reach here (their $user->company_id is set), so no cross-tenant path
        // is introduced.
        if (!$companyId) {
            $companyId = $this->bindCompanyFromOpsWarehouse($ops);
        }

        // Still no tenant → refuse the batch. A NULL company_id would (a) make the scoped dedup
        // match nothing so ops double-apply, and (b) stamp entity rows with NULL company_id
        // (orphaned/leak-prone). Bind a site first.
        if (!$companyId) {
            return response()->json([
                'success' => false,
                'message' => 'No tenant is bound for this offline sync — select a site (or a warehouse on the transaction) first.',
            ], 422);
        }

        // SERVER-SIDE ENFORCEMENT of the per-company offline toggle (mirrors
        // PosController@sync_offline_sales). Offline is a per-company setting, so it's checked
        // ONCE for the whole batch. If disabled, every op is returned 'rejected' (terminal) so
        // the client drops them to its dead-letter store instead of retrying forever — a stale
        // client can't push offline returns/quotations/adjustments/etc. for a disabled company.
        $co0 = \App\Models\Company::find($companyId);
        if ($co0 && isset($co0->offline_enabled) && (int) $co0->offline_enabled === 0) {
            foreach ($ops as $op) {
                $results[] = [
                    'client_uuid' => isset($op['client_uuid']) ? $op['client_uuid'] : null,
                    'status'      => 'rejected',
                    'message'     => 'Offline mode is disabled for this company — the offline change was not accepted.',
                ];
            }
            return response()->json([
                'success'   => true,
                'synced_at' => Carbon::now()->toIso8601String(),
                'results'   => $results,
            ]);
        }

        foreach ($ops as $op) {
            $uuid    = isset($op['client_uuid']) ? $op['client_uuid'] : null;
            $entity  = isset($op['entity']) ? $op['entity'] : null;
            $opType  = isset($op['op']) ? $op['op'] : 'create';
            $payload = isset($op['payload']) ? (array) $op['payload'] : [];

            if (empty($uuid) || empty($entity)) {
                $results[] = ['client_uuid' => $uuid, 'status' => 'error', 'message' => 'Missing client_uuid or entity'];
                continue;
            }
            if (!OfflineEntities::supports($entity)) {
                $results[] = ['client_uuid' => $uuid, 'status' => 'error', 'message' => "Unsupported entity: {$entity}"];
                continue;
            }

            // Already applied? Scope by company — client_uuid is device-minted and only unique
            // WITHIN a tenant (UNIQUE index is composite (company_id, client_uuid)). An unscoped
            // lookup would let one tenant's uuid match another's, dropping the write and leaking
            // the other tenant's target_id.
            $existing = DB::table('offline_op_log')
                ->where('company_id', $companyId)
                ->where('client_uuid', $uuid)
                ->first();
            if ($existing) {
                $results[] = ['client_uuid' => $uuid, 'status' => 'duplicate', 'target_id' => $existing->target_id];
                continue;
            }

            // Rebuild the request the online screen would have sent, authenticated as the user.
            $opReq = new Request();
            $opReq->replace($payload);
            $opReq->setUserResolver(function ($guard = null) use ($user) {
                return $user;
            });
            // store() helpers read Auth::user() directly; bind it for this replay.
            Auth::setUser($user);
            Auth::guard('api')->setUser($user);

            // The target store() methods use the request() HELPER (the container's "request"),
            // not the argument, for validation. Swap it to our op request for the call so
            // validation + input read the queued payload, then restore it afterwards.
            $originalRequest = app()->bound('request') ? app('request') : null;
            app()->instance('request', $opReq);

            // For update/delete the target record id travels in the payload.
            $recordId = isset($payload['id']) ? $payload['id'] : (isset($payload['target_id']) ? $payload['target_id'] : null);

            // A master-data edit captured on a desktop carries THAT device's row id, which differs
            // on the cloud. Re-resolve the target by its natural key (code/name) so the right row
            // updates (product, client, supplier, category, brand, unit).
            if ($opType === 'update' || $opType === 'delete') {
                $mk = \App\Support\ProductResolver::masterKey($entity);
                if ($mk !== null) {
                    $resolved = \App\Support\ProductResolver::idByKey($entity, $companyId, $payload[$mk[1]] ?? null);
                    if ($resolved) {
                        $recordId = $resolved;
                    }
                }
            }

            try {
                $targetId = null;
                DB::transaction(function () use ($entity, $opReq, $uuid, $opType, $companyId, $recordId, &$targetId) {
                    // For master-data creates, capture the real new id by diffing the primary
                    // model's max id around the call (store() returns only {success:true}).
                    $modelClass = OfflineEntities::primaryModel($entity);
                    $beforeMax = ($opType === 'create' && $modelClass)
                        ? (int) $modelClass::withoutGlobalScopes()->max('id')
                        : null;

                    $response = OfflineEntities::apply($entity, $opType, $opReq, $recordId);

                    if ($opType === 'create' && $modelClass) {
                        $afterMax = (int) $modelClass::withoutGlobalScopes()->max('id');
                        $targetId = $afterMax > $beforeMax ? $afterMax : null;
                    } elseif ($opType === 'update' || $opType === 'delete') {
                        $targetId = $recordId;
                    } else {
                        $targetId = $this->extractId($response);
                    }

                    DB::table('offline_op_log')->insert([
                        'company_id'  => $companyId,
                        'client_uuid' => $uuid,
                        'entity'      => $entity,
                        'op'          => $opType,
                        'target_id'   => $targetId,
                        'status'      => 'applied',
                        'applied_at'  => Carbon::now(),
                        'created_at'  => Carbon::now(),
                        'updated_at'  => Carbon::now(),
                    ]);
                }, 10);

                $results[] = ['client_uuid' => $uuid, 'status' => 'created', 'target_id' => $targetId];
            } catch (\Throwable $e) {
                // A concurrent request slipping the same uuid past the read check hits the UNIQUE
                // index — treat as duplicate (retry-safe), not error. Scope by company to match the
                // composite unique index and never surface another tenant's row.
                $dup = DB::table('offline_op_log')
                    ->where('company_id', $companyId)
                    ->where('client_uuid', $uuid)
                    ->first();
                if ($dup) {
                    $results[] = ['client_uuid' => $uuid, 'status' => 'duplicate', 'target_id' => $dup->target_id];
                } elseif ($this->isTransient($e)) {
                    // DB was momentarily down/contended (deadlock, lock timeout, lost connection).
                    // Retrying LATER can succeed → tell the client to keep it and try again.
                    $results[] = ['client_uuid' => $uuid, 'status' => 'error', 'message' => 'Temporary sync failure — will retry.'];
                } else {
                    // PERMANENT failure (validation, a referenced product/record no longer exists,
                    // a business rule refused it). Retrying will NEVER succeed, so tell the client
                    // to DROP this op. Without this, a "poison" op (e.g. a line referencing a product
                    // not in the DB) stays in the outbox and re-hits the DB every ~60s forever on
                    // every device — a self-inflicted DoS that looks like "the DB is down".
                    $results[] = ['client_uuid' => $uuid, 'status' => 'rejected', 'message' => $this->humanError($e)];
                }
            } finally {
                // Always restore the original container request.
                if ($originalRequest !== null) {
                    app()->instance('request', $originalRequest);
                }
            }
        }

        return response()->json([
            'success'   => true,
            'synced_at' => Carbon::now()->toIso8601String(),
            'results'   => $results,
        ]);
    }

    /**
     * Is this failure worth RETRYING (the DB was momentarily unavailable/contended), or is it
     * PERMANENT (validation / missing record / business rule) and should be dropped?
     *
     * Only recognised transient DB conditions retry; everything else is permanent. This is the
     * fix for the "poison op" DB-hammer: an op that can never succeed (e.g. a line referencing a
     * product that isn't in the DB) must NOT loop forever.
     */
    private function isTransient(\Throwable $e): bool
    {
        // MySQL driver error numbers that mean "try again later".
        $transientDriverCodes = [
            1213, // deadlock found
            1205, // lock wait timeout exceeded
            2006, // MySQL server has gone away
            2013, // lost connection during query
            1040, // too many connections
            1041, // out of memory
            2002, // can't connect (socket)
            2003, // can't connect (TCP)
        ];
        $needles = [
            'deadlock', 'lock wait timeout', 'server has gone away', 'lost connection',
            'too many connections', 'connection refused', 'could not find driver',
        ];

        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            if ($cur instanceof \PDOException || $cur instanceof \Illuminate\Database\QueryException) {
                if (isset($cur->errorInfo[1]) && in_array((int) $cur->errorInfo[1], $transientDriverCodes, true)) {
                    return true;
                }
            }
            $msg = strtolower($cur->getMessage());
            foreach ($needles as $needle) {
                if (strpos($msg, $needle) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A short, safe reason for a permanently-rejected op (shown to the cashier). */
    private function humanError(\Throwable $e): string
    {
        if ($e instanceof \Illuminate\Validation\ValidationException) {
            $all = $e->validator->errors()->all();
            if (!empty($all)) {
                return $all[0];
            }
        }
        if ($e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
            return 'A referenced record no longer exists.';
        }

        return 'This offline change could not be applied and was discarded.';
    }

    /**
     * Best-effort real-id extraction from a store() JSON response.
     * Phase 1 doesn't need it (references are to existing rows); Phase 2 will enrich specific
     * adapters to always return the new id for reference remapping.
     */
    private function extractId($response)
    {
        try {
            if (is_object($response) && method_exists($response, 'getContent')) {
                $data = json_decode($response->getContent(), true);
                if (is_array($data)) {
                    return $data['id'] ?? ($data['data']['id'] ?? null);
                }
            }
        } catch (\Throwable $e) {
            // ignore — id is optional in Phase 1
        }
        return null;
    }
}
