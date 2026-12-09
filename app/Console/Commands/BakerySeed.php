<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Generate a realistic BAKERY catalog (with variants) for ONE shop.
 *
 * Bakery goods aren't pre-barcoded (sold fresh at the counter), so this synthesises a catalog: each
 * item is a variant product whose variants are weight/pack/size/flavor (e.g. "2 lb", "Pack of 12",
 * "Choco Chip / 500g"), each with a generated valid EAN-13 barcode (company-scoped so codes never
 * collide across shops) and a price that scales with the tier. Tagged `BakeryGen` for rollback.
 *
 *   php artisan bakery:seed {company} [--stock=50] [--dry-run]
 */
class BakerySeed extends Command
{
    protected $signature = 'bakery:seed {company} {--stock=50} {--dry-run}';
    protected $description = 'Generate a bakery catalog with variants for a shop.';

    private $barcodeCounter = 1;
    private $company = 0;

    public function handle()
    {
        $company = (int) $this->argument('company');
        $this->company = $company;
        $stock = (int) $this->option('stock');
        $dry   = (bool) $this->option('dry-run');

        if (!DB::table('companies')->where('id', $company)->exists()) { $this->error("Company #$company not found."); return 1; }
        if (DB::table('products')->where('company_id', $company)->where('note', 'like', '%BakeryGen%')->exists()) {
            $this->error('This shop already has a generated bakery catalog (delete the BakeryGen products to re-seed).');
            return 1;
        }

        $warehouses = DB::table('warehouses')->where('company_id', $company)->pluck('id')->all();
        $unitId = $this->getOrCreateUnit($company, $dry);

        $WT   = [['1 lb', 0], ['2 lb', 650], ['3 lb', 1350]];     // cake weights
        $PK   = [['Pack of 6', 0], ['Pack of 12', 350]];          // cupcakes/buns
        // [section, name, basePrice, dim1 = [[label,delta]...] (or []), dim2 = flavors/none]
        $defs = [
            ['Cakes', 'Chocolate Cake', 900, $WT, []],
            ['Cakes', 'Vanilla Cake', 850, $WT, []],
            ['Cakes', 'Strawberry Cake', 950, $WT, []],
            ['Cakes', 'Red Velvet Cake', 1150, $WT, []],
            ['Cakes', 'Black Forest Cake', 1200, $WT, []],
            ['Cakes', 'Fruit Cake', 1050, $WT, []],
            ['Cakes', 'Coffee Cake', 1000, $WT, []],
            ['Cakes', 'Pineapple Cake', 950, $WT, []],
            ['Cakes', 'Chocolate Fudge Cake', 1300, $WT, []],
            ['Cupcakes', 'Chocolate Cupcakes', 420, $PK, []],
            ['Cupcakes', 'Vanilla Cupcakes', 400, $PK, []],
            ['Cupcakes', 'Red Velvet Cupcakes', 480, $PK, []],
            ['Cupcakes', 'Blueberry Muffins', 450, $PK, []],
            ['Cupcakes', 'Chocolate Chip Muffins', 450, $PK, []],
            ['Breads', 'Milk Bread', 130, [['Small', 0], ['Large', 50], ['Family', 110]], []],
            ['Breads', 'Brown Bread', 170, [['Large', 0], ['Family', 60]], []],
            ['Breads', 'Bun', 100, $PK, []],
            ['Breads', 'Sheermal', 120, [['Single', 0], ['Pack of 4', 360]], []],
            ['Breads', 'Rusk', 160, [['Small', 0], ['Large', 80]], []],
            ['Pastries', 'Chocolate Pastry', 160, [['Single', 0], ['Box of 6', 700]], []],
            ['Pastries', 'Cream Roll', 110, [['Single', 0], ['Pack of 4', 350]], []],
            ['Pastries', 'Cookies', 320, [['250g', 0], ['500g', 280]], ['Choco Chip', 'Butter', 'Almond']],
            ['Pastries', 'Biscuits', 220, [['Family Pack', 0]], ['Zeera', 'Coconut', 'Pista']],
            ['Pastries', 'Brownie', 180, [['Single', 0], ['Box of 6', 800]], []],
            ['Snacks', 'Chicken Patties', 280, [['Pack of 4', 0], ['Pack of 6', 150]], []],
            ['Snacks', 'Vegetable Samosa', 180, [['Pack of 6', 0], ['Pack of 12', 150]], []],
            ['Snacks', 'Donut', 120, [], ['Chocolate', 'Strawberry', 'Sugar Glazed']],
            ['Snacks', 'Chicken Roll', 200, [['Single', 0], ['Pack of 4', 600]], []],
            ['Snacks', 'Pizza Slice', 250, [], ['Chicken', 'Vegetable']],
            ['Snacks', 'Cake Rusk', 220, [['250g', 0], ['500g', 180]], []],
        ];

        $cats = [];
        foreach (array_unique(array_column($defs, 0)) as $sec) { $cats[$sec] = $dry ? 0 : $this->getOrCreateCat($company, $sec); }

        $prods = 0; $vars = 0; $now = now();
        foreach ($defs as [$section, $name, $base, $dim1, $dim2]) {
            $combos = [];
            foreach (($dim1 ?: [['', 0]]) as [$l1, $delta]) {
                foreach (($dim2 ?: ['']) as $c) {
                    $label = trim(($c !== '' ? $c : '') . ($c !== '' && $l1 !== '' ? ' / ' : '') . $l1);
                    if ($label === '') $label = 'Standard';
                    $combos[] = [$label, $base + $delta];
                }
            }
            if ($dry) { $prods++; $vars += count($combos); continue; }

            DB::transaction(function () use ($company, $cats, $section, $name, $base, $combos, $unitId, $warehouses, $stock, $now, &$prods, &$vars) {
                $pid = DB::table('products')->insertGetId([
                    'code' => $this->ean13(), 'Type_barcode' => 'EAN13', 'name' => mb_substr($name, 0, 190),
                    'cost' => (int) floor($base * 0.6), 'price' => $base, 'category_id' => $cats[$section], 'brand_id' => null,
                    'unit_id' => $unitId, 'unit_sale_id' => $unitId, 'unit_purchase_id' => $unitId,
                    'TaxNet' => 0, 'tax_method' => '1',
                    'note' => 'Section: ' . $section . ' | Generated bakery catalog | BakeryGen',
                    'stock_alert' => 0, 'is_variant' => 1, 'is_active' => 1, 'type' => 'is_single',
                    'company_id' => $company, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $prods++;
                foreach ($combos as [$label, $price]) {
                    $vid = DB::table('product_variants')->insertGetId([
                        'product_id' => $pid, 'name' => $label, 'cost' => (int) floor($price * 0.6), 'price' => $price,
                        'code' => $this->ean13(), 'image' => 'no-image.png', 'qty' => 0, 'company_id' => $company,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    foreach ($warehouses as $wid) {
                        DB::table('product_warehouse')->insert([
                            'product_id' => $pid, 'warehouse_id' => $wid, 'product_variant_id' => $vid,
                            'qte' => $stock, 'manage_stock' => 1, 'company_id' => $company,
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                    }
                    $vars++;
                }
            });
            $this->output->write('.');
        }
        $this->newLine();
        $this->info(($dry ? '[DRY] would create ' : 'Created ') . "$prods products + $vars variants.");
        return 0;
    }

    private function ean13(): string
    {
        $body = '2' . str_pad((string) $this->company, 3, '0', STR_PAD_LEFT) . str_pad((string) $this->barcodeCounter++, 8, '0', STR_PAD_LEFT);
        $sum = 0;
        for ($i = 0; $i < 12; $i++) { $sum += ((int) $body[$i]) * (($i % 2 === 0) ? 1 : 3); }
        return $body . ((10 - ($sum % 10)) % 10);
    }

    private function getOrCreateCat(int $company, string $name): int
    {
        $row = DB::table('categories')->where('company_id', $company)->where('name', $name)->first();
        return $row ? $row->id : DB::table('categories')->insertGetId([
            'code' => strtoupper(substr($name, 0, 6)), 'name' => $name, 'company_id' => $company,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function getOrCreateUnit(int $company, bool $dry): int
    {
        $row = DB::table('units')->where('company_id', $company)->where('name', 'Piece')->first();
        if ($row) return $row->id;
        if ($dry) return 0;
        return DB::table('units')->insertGetId([
            'name' => 'Piece', 'ShortName' => 'Pc', 'operator' => '*', 'operator_value' => 1,
            'company_id' => $company, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
