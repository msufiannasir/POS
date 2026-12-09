<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Import the DRAP (Pakistan) registered-drugs list into ONE shop as products.
 *
 * Source = the server-rendered HTML of https://eapp.dra.gov.pk/smpc_list_view.php (saved to a file
 * and passed in). Each row => a product: code = Registration Number, Type_barcode = CODE128
 * (scannable), name = Product Name, note carries Generic + Manufacturer + "DRAP Reg:" tag, a random
 * cheap price, category "Pharmaceuticals", unit "Piece", and a 0-qty stock row per warehouse.
 *
 * Safe to re-run: a reg number already present for the company is skipped. Scoped to --company only.
 *
 *   php artisan drap:import {company} {file} [--limit=0] [--dry-run] [--price-min=50] [--price-max=500]
 */
class DrapImport extends Command
{
    protected $signature = 'drap:import {company : company_id to import INTO}
                            {file : path to the saved smpc_list_view.php HTML}
                            {--limit=0 : only import the first N rows (0 = all)}
                            {--dry-run : parse + report, insert nothing}
                            {--price-min=50}
                            {--price-max=500}';

    protected $description = 'Import the DRAP registered-drugs list into a shop as products (company-scoped).';

    public function handle()
    {
        $company = (int) $this->argument('company');
        $file    = (string) $this->argument('file');
        $limit   = (int) $this->option('limit');
        $dry     = (bool) $this->option('dry-run');
        $pMin    = max(1, (int) $this->option('price-min'));
        $pMax    = max($pMin, (int) $this->option('price-max'));

        if (!DB::table('companies')->where('id', $company)->exists()) {
            $this->error("Company #$company not found."); return 1;
        }
        if (!is_file($file)) { $this->error("File not found: $file"); return 1; }

        // Resolve (or create) the category + unit this shop will use.
        $categoryId = $this->getOrCreateCategory($company, 'Pharmaceuticals', $dry);
        $unitId     = $this->getOrCreateUnit($company, 'Piece', 'Pc', $dry);
        $warehouses = DB::table('warehouses')->where('company_id', $company)->pluck('id')->all();
        $this->info("company=$company  category=$categoryId  unit=$unitId  warehouses=[" . implode(',', $warehouses) . "]");

        $rows = $this->parse($file);
        $this->info('Parsed ' . count($rows) . ' rows from the HTML.');
        if ($limit > 0) { $rows = array_slice($rows, 0, $limit); $this->info("Limited to $limit rows."); }

        // Preload existing codes for this company so re-runs skip fast.
        $existing = DB::table('products')->where('company_id', $company)->pluck('code')->flip();

        $ins = 0; $skip = 0; $now = now();
        $batch = [];
        foreach ($rows as $i => $r) {
            if ($r['reg'] === '' || $r['name'] === '') { $skip++; continue; }
            if (isset($existing[$r['reg']])) { $skip++; continue; }
            $existing[$r['reg']] = true;  // guard dupes within this run too
            $batch[] = $r;
            if (count($batch) >= 200) { $ins += $this->flush($batch, $company, $categoryId, $unitId, $warehouses, $pMin, $pMax, $dry, $now); $batch = []; $this->output->write('.'); }
        }
        if ($batch) { $ins += $this->flush($batch, $company, $categoryId, $unitId, $warehouses, $pMin, $pMax, $dry, $now); }

        $this->newLine();
        $this->info(($dry ? '[DRY RUN] would insert' : 'Inserted') . " $ins products, skipped $skip (dupe/empty).");
        return 0;
    }

    /** Insert a batch of products (+ stock rows) in one transaction. Returns inserted count. */
    private function flush(array $batch, int $company, int $categoryId, int $unitId, array $warehouses, int $pMin, int $pMax, bool $dry, $now): int
    {
        if ($dry) return count($batch);
        $done = 0;
        DB::transaction(function () use ($batch, $company, $categoryId, $unitId, $warehouses, $pMin, $pMax, $now, &$done) {
            foreach ($batch as $r) {
                $price = mt_rand((int) ($pMin / 10), (int) ($pMax / 10)) * 10;   // round tens, "cheap"
                $cost  = (int) floor($price * 0.75);
                $note  = 'Generic: ' . $r['generic'] . ' | Mfr: ' . $r['company'] . ' | DRAP Reg: ' . $r['reg'];
                $pid = DB::table('products')->insertGetId([
                    'code'             => $r['reg'],
                    'Type_barcode'     => 'CODE128',
                    'name'             => mb_substr($r['name'], 0, 190),
                    'cost'             => $cost,
                    'price'            => $price,
                    'category_id'      => $categoryId,
                    'brand_id'         => null,
                    'unit_id'          => $unitId,
                    'unit_sale_id'     => $unitId,
                    'unit_purchase_id' => $unitId,
                    'TaxNet'           => 0,
                    'tax_method'       => '1',
                    'note'             => mb_substr($note, 0, 60000),
                    'stock_alert'      => 0,
                    'is_variant'       => 0,
                    'is_active'        => 1,
                    'type'             => 'is_single',
                    'company_id'       => $company,
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ]);
                foreach ($warehouses as $wid) {
                    DB::table('product_warehouse')->insert([
                        'product_id'         => $pid,
                        'warehouse_id'       => $wid,
                        'product_variant_id' => null,
                        'qte'                => 0,
                        'manage_stock'       => 1,
                        'company_id'         => $company,
                        'created_at'         => $now,
                        'updated_at'         => $now,
                    ]);
                }
                $done++;
            }
        });
        return $done;
    }

    /** Parse the DRAP HTML table into [{reg,name,generic,company}] rows. */
    private function parse(string $file): array
    {
        $html = file_get_contents($file);
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $xp = new \DOMXPath($dom);
        $out = [];
        foreach ($xp->query('//tr') as $tr) {
            $tds = $xp->query('.//td', $tr);
            if ($tds->length < 5) continue;   // header (th) or malformed
            $cell = fn($n) => trim(preg_replace('/\s+/', ' ', $tds->item($n)->textContent));
            $reg = $cell(1);
            if ($reg === '' || !preg_match('/\d/', $reg)) continue;
            $out[] = ['reg' => $reg, 'name' => $cell(2), 'generic' => $cell(3), 'company' => $cell(4)];
        }
        return $out;
    }

    private function getOrCreateCategory(int $company, string $name, bool $dry): int
    {
        $row = DB::table('categories')->where('company_id', $company)->where('name', $name)->first();
        if ($row) return $row->id;
        if ($dry) return 0;
        return DB::table('categories')->insertGetId([
            'code' => 'PHARMA', 'name' => $name, 'company_id' => $company,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function getOrCreateUnit(int $company, string $name, string $short, bool $dry): int
    {
        $row = DB::table('units')->where('company_id', $company)->where('name', $name)->first();
        if ($row) return $row->id;
        if ($dry) return 0;
        return DB::table('units')->insertGetId([
            'name' => $name, 'ShortName' => $short, 'base_unit' => null,
            'operator' => '*', 'operator_value' => 1, 'company_id' => $company,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
