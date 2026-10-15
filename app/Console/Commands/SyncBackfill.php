<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Backfill the desktop → cloud outbox for sales that were saved locally but never queued.
 *
 * The outbox capture in PosController@CreatePOS runs AFTER the sale commits and does not fail
 * the sale — so if the capture ever errors (classic case: an OLD desktop build whose bundled
 * DB had no sync_outbox table yet), the sale is kept locally but silently never syncs. This
 * command finds every local sale with no sync_outbox row and reconstructs its create_pos
 * payload from the stored sale + sale_details, so `sync:push` can replay it to the cloud.
 *
 * Idempotent: a sale that already has an outbox row is skipped. Safe to run repeatedly.
 */
class SyncBackfill extends Command
{
    protected $signature = 'sync:backfill {--dry : Report what would be queued, write nothing}';
    protected $description = 'Queue locally-saved sales that were never captured into the sync outbox.';

    public function handle(): int
    {
        if (!DB::getSchemaBuilder()->hasTable('sync_outbox')) {
            $this->error('sync_outbox table does not exist here — nothing to backfill into.');
            return self::FAILURE;
        }

        $sales = DB::table('sales')
            ->whereNotIn('id', function ($q) {
                $q->select('local_id')->from('sync_outbox')->where('entity', 'sale')->whereNotNull('local_id');
            })
            ->orderBy('id')
            ->get();

        if ($sales->isEmpty()) {
            $this->info('Nothing to backfill — every local sale is already in the outbox.');
            return self::SUCCESS;
        }

        $this->line("Found {$sales->count()} sale(s) with no outbox row.");
        $dry = (bool) $this->option('dry');
        $done = 0;

        foreach ($sales as $s) {
            $payload = $this->buildPayload($s);
            if ($payload === null) {
                $this->warn("  sale {$s->id} ({$s->Ref}): no line items — skipped.");
                continue;
            }
            if ($dry) {
                $this->line("  would queue sale {$s->id} ({$s->Ref}) total {$s->GrandTotal}");
                $done++;
                continue;
            }
            DB::table('sync_outbox')->insert([
                'company_id' => $s->company_id,
                'entity'     => 'sale',
                'op'         => 'create',
                'client_uuid' => (string) Str::uuid(),
                'payload'    => json_encode($payload),
                'local_id'   => $s->id,
                'local_ref'  => $s->Ref,
                'status'     => 'pending',
                'attempts'   => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->line("  queued sale {$s->id} ({$s->Ref}) total {$s->GrandTotal}");
            $done++;
        }

        $this->info(($dry ? 'Would queue' : 'Queued') . " {$done} sale(s). " . ($dry ? '' : "Run 'php artisan sync:push' to send them to the cloud."));
        return self::SUCCESS;
    }

    /** Rebuild the create_pos request body for one saved sale (the exact shape the outbox stores). */
    private function buildPayload(object $s): ?array
    {
        $rows = DB::table('sale_details')->where('sale_id', $s->id)->get();
        if ($rows->isEmpty()) {
            return null;
        }

        $details = [];
        $i = 0;
        foreach ($rows as $d) {
            $i++;
            $p = DB::table('products')->where('id', $d->product_id)->first();
            $unit = DB::table('units')->where('id', $d->sale_unit_id)->value('ShortName');
            $price = (float) $d->price;
            $details[] = [
                'current'            => 100000,          // stock snapshot hint; cloud uses its own stock
                'fix_stock'          => 100000,
                'quantity'           => (float) $d->quantity,
                'code'               => $p->code ?? null,
                'product_variant_id' => $d->product_variant_id,
                'discount'           => 0,
                'DiscountNet'        => 0,
                'discount_Method'    => '1',
                'discount_mode'      => 'percent',
                'discount_input'     => 0,
                'discount_flat_input' => 0,
                'keep_stock'         => false,
                'product_id'         => (int) $d->product_id,
                'product_type'       => $p->type ?? 'is_single',
                'name'               => $p->name ?? null,
                'Net_price'          => $price,
                'Total_price'        => $price,
                'Unit_price'         => $price,
                'taxe'               => 0,
                'tax_method'         => '1',
                'tax_percent'        => 0,
                'unitSale'           => $unit,
                'fix_price'          => $price,
                'sale_unit_id'       => (int) $d->sale_unit_id,
                'is_imei'            => 0,
                'imei_number'        => null,
                'detail_id'          => $i,
                'subtotal'           => (float) $d->total,
            ];
        }

        $gt = (float) $s->GrandTotal;
        return [
            'client_id'        => (int) $s->client_id,
            'warehouse_id'     => (int) $s->warehouse_id,
            'tax_rate'         => 0,
            'TaxNet'           => 0,
            'discount'         => 0,
            'discount_percentage' => 0,
            'shipping'         => 0,
            'notes'            => null,
            'customer_name'    => null,
            'customer_phone'   => null,
            'customer_address' => null,
            'note'             => null,
            'details'          => $details,
            'GrandTotal'       => $gt,
            'payment'          => [
                'Reglement'       => 'cash',
                'amount'          => $gt,
                'received_amount' => null,
                'account_id'      => null,
                'notes'           => null,
            ],
            'account_id'      => null,
            'amount'          => number_format($gt, 2, '.', ''),
            'received_amount' => number_format($gt, 2, '.', ''),
            'change'          => '0.00',
        ];
    }
}
