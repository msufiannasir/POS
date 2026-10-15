<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Live -> Local sync for the remaining transaction types (purchase, sales return, purchase
 * return, transfer) + payments. Mirrors sales:
 *   - sync_origin : 'cloud' = made on the live site (flows DOWN to the shops) | 'desktop' = a
 *                   shop txn replayed up (never re-sent down) | NULL = legacy.
 *   - client_uuid : stable idempotency key so the pull serves the same uuid each time and the
 *                   shop dedups via offline_op_log. `purchases` already has it; the others don't.
 */
return new class extends Migration
{
    /** [table => needsClientUuid] */
    private array $tables = [
        'purchases'         => false, // already has client_uuid
        'sale_returns'      => true,
        'purchase_returns'  => true,
        'transfers'         => true,
        'payment_sales'     => true,
        'payment_purchases' => true,
    ];

    public function up(): void
    {
        foreach ($this->tables as $table => $needsUuid) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($table, $needsUuid) {
                if (!Schema::hasColumn($table, 'sync_origin')) {
                    $t->string('sync_origin', 10)->nullable()->index();
                }
                if ($needsUuid && !Schema::hasColumn($table, 'client_uuid')) {
                    $t->char('client_uuid', 36)->nullable()->index();
                }
            });
        }

        // CLOUD-side down-sync queue: the EXACT create payload of each cloud-made transaction,
        // captured at create time and served verbatim to the shops (so there is no fragile
        // per-type payload reconstruction). The shop replays it through sync_ops (deduped by
        // client_uuid in offline_op_log). Lives on both DBs; only the cloud writes to it.
        if (!Schema::hasTable('cloud_outbox')) {
            Schema::create('cloud_outbox', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id')->index();
                $t->string('entity', 40);
                $t->string('op', 12)->default('create');
                $t->string('client_uuid', 64)->unique();
                $t->longText('payload');
                $t->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->tables) as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (Schema::hasColumn($table, 'sync_origin')) {
                    $t->dropColumn('sync_origin');
                }
            });
        }
    }
};
