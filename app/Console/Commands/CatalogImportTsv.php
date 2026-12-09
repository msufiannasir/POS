<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Import a catalog TSV (code<TAB>name<TAB>brand<TAB>category) into ONE shop as products.
 *
 * Used for the Open Food Facts (open data, ODbL) Pakistani grocery import into the General Store.
 * code = EAN barcode (real, scannable). Barcode TYPE is auto-detected (valid EAN13/EAN8 else
 * CODE128). Random cheap price, configurable stock, a single "Grocery" category + Piece unit,
 * brand/category/source kept in the note (with ODbL attribution) and an "OFF:" tag for rollback.
 *
 * Company-scoped + idempotent (a code already present for the company is skipped).
 *
 *   php artisan catalog:import-tsv {company} {tsv} [--source=OFF] [--stock=100] [--price-min=50] [--price-max=500] [--category=Grocery] [--dry-run]
 */
class CatalogImportTsv extends Command
{
    protected $signature = 'catalog:import-tsv {company} {tsv}
                            {--source=OFF}
                            {--attribution=Open Food Facts (ODbL)}
                            {--stock=100}
                            {--price-min=50}
                            {--price-max=500}
                            {--category=Grocery}
                            {--dry-run}';

    protected $description = 'Import a catalog TSV (code,name,brand,category) into a shop as products.';

    public function handle()
    {
        $company = (int) $this->argument('company');
        $tsv     = (string) $this->argument('tsv');
        $source  = (string) $this->option('source');
        $stock   = (int) $this->option('stock');
        $pMin    = max(1, (int) $this->option('price-min'));
        $pMax    = max($pMin, (int) $this->option('price-max'));
        $catName = (string) $this->option('category');
        $attrib  = (string) $this->option('attribution');
        $dry     = (bool) $this->option('dry-run');

        if (!DB::table('companies')->where('id', $company)->exists()) { $this->error("Company #$company not found."); return 1; }
        if (!is_file($tsv)) { $this->error("TSV not found: $tsv"); return 1; }

        $categoryId = $this->getOrCreate('categories', $company, ['name' => $catName], ['code' => strtoupper(substr($catName,0,6))], $dry);
        $unitId     = $this->getOrCreate('units', $company, ['name' => 'Piece'], ['ShortName' => 'Pc', 'operator' => '*', 'operator_value' => 1], $dry);
        $warehouses = DB::table('warehouses')->where('company_id', $company)->pluck('id')->all();
        $this->info("company=$company category=$categoryId unit=$unitId warehouses=[" . implode(',', $warehouses) . "] stock=$stock");

        $existing = DB::table('products')->where('company_id', $company)->pluck('code')->flip();
        $ins = 0; $skip = 0; $now = now(); $batch = [];
        foreach (file($tsv, FILE_IGNORE_NEW_LINES) as $line) {
            $p = explode("\t", $line);
            $code = trim($p[0] ?? ''); $name = trim($p[1] ?? '');
            if ($code === '' || $name === '') { $skip++; continue; }
            if (isset($existing[$code])) { $skip++; continue; }
            $existing[$code] = true;
            $batch[] = ['code' => $code, 'name' => $name, 'brand' => trim($p[2] ?? ''), 'cat' => trim($p[3] ?? '')];
            if (count($batch) >= 200) { $ins += $this->flush($batch, $company, $categoryId, $unitId, $warehouses, $pMin, $pMax, $stock, $source, $attrib, $dry, $now); $batch = []; $this->output->write('.'); }
        }
        if ($batch) { $ins += $this->flush($batch, $company, $categoryId, $unitId, $warehouses, $pMin, $pMax, $stock, $source, $attrib, $dry, $now); }
        $this->newLine();
        $this->info(($dry ? '[DRY] would insert ' : 'Inserted ') . "$ins products, skipped $skip.");
        return 0;
    }

    private function flush(array $batch, int $company, int $categoryId, int $unitId, array $warehouses, int $pMin, int $pMax, int $stock, string $source, string $attrib, bool $dry, $now): int
    {
        if ($dry) return count($batch);
        $done = 0;
        DB::transaction(function () use ($batch, $company, $categoryId, $unitId, $warehouses, $pMin, $pMax, $stock, $source, $attrib, $now, &$done) {
            foreach ($batch as $r) {
                $price = mt_rand((int) ($pMin / 10), (int) ($pMax / 10)) * 10;
                $cost  = (int) floor($price * 0.75);
                $note  = 'Brand: ' . $r['brand'] . ' | Cat: ' . $r['cat'] . ' | Source: ' . $attrib . ' | ' . $source . ': ' . $r['code'];
                $pid = DB::table('products')->insertGetId([
                    'code' => $r['code'], 'Type_barcode' => $this->barcodeType($r['code']),
                    'name' => mb_substr($r['name'], 0, 190), 'cost' => $cost, 'price' => $price,
                    'category_id' => $categoryId, 'brand_id' => null,
                    'unit_id' => $unitId, 'unit_sale_id' => $unitId, 'unit_purchase_id' => $unitId,
                    'TaxNet' => 0, 'tax_method' => '1', 'note' => mb_substr($note, 0, 60000),
                    'stock_alert' => 0, 'is_variant' => 0, 'is_active' => 1, 'type' => 'is_single',
                    'company_id' => $company, 'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach ($warehouses as $wid) {
                    DB::table('product_warehouse')->insert([
                        'product_id' => $pid, 'warehouse_id' => $wid, 'product_variant_id' => null,
                        'qte' => $stock, 'manage_stock' => 1, 'company_id' => $company,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                $done++;
            }
        });
        return $done;
    }

    /** Valid EAN13 → EAN13, valid EAN8 → EAN8, else CODE128 (so the label printer never chokes). */
    private function barcodeType(string $code): string
    {
        if (ctype_digit($code) && strlen($code) === 13 && $this->eanCheck($code)) return 'EAN13';
        if (ctype_digit($code) && strlen($code) === 8  && $this->eanCheck($code)) return 'EAN8';
        return 'CODE128';
    }
    private function eanCheck(string $code): bool
    {
        $d = str_split($code);
        $check = (int) array_pop($d);
        $d = array_reverse($d);   // index 0 = rightmost data digit (weight 3,1,3,1… from the right)
        $sum = 0;
        foreach ($d as $i => $dg) { $sum += ((int) $dg) * (($i % 2 === 0) ? 3 : 1); }
        return ((10 - ($sum % 10)) % 10) === $check;
    }

    private function getOrCreate(string $table, int $company, array $match, array $extra, bool $dry): int
    {
        $row = DB::table($table)->where('company_id', $company)->where($match)->first();
        if ($row) return $row->id;
        if ($dry) return 0;
        return DB::table($table)->insertGetId(array_merge($match, $extra, ['company_id' => $company, 'created_at' => now(), 'updated_at' => now()]));
    }
}
