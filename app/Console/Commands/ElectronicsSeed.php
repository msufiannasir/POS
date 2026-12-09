<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Generate a realistic ELECTRONICS catalog (with variants) for ONE shop.
 *
 * Like clothing, there's no clean open electronics-barcode dataset, so this synthesises a sensible
 * catalog: each model is a variant product whose variants are spec×color (e.g. "128GB / Black",
 * "55 inch", "Core i5 / 8GB / 512GB / Silver"), each with a generated valid EAN-13 barcode (prefix
 * 20 = in-store range) and a price that scales with the spec tier. Tagged `ElectronicsGen` for
 * rollback; refuses to re-seed a shop that already has it.
 *
 *   php artisan electronics:seed {company} [--stock=50] [--dry-run]
 */
class ElectronicsSeed extends Command
{
    protected $signature = 'electronics:seed {company} {--stock=50} {--dry-run}';
    protected $description = 'Generate an electronics catalog with variants for a shop.';

    private $barcodeCounter = 1;
    private $company = 0;

    public function handle()
    {
        $company = (int) $this->argument('company');
        $this->company = $company;
        $stock   = (int) $this->option('stock');
        $dry     = (bool) $this->option('dry-run');

        if (!DB::table('companies')->where('id', $company)->exists()) { $this->error("Company #$company not found."); return 1; }
        if (DB::table('products')->where('company_id', $company)->where('note', 'like', '%ElectronicsGen%')->exists()) {
            $this->error('This shop already has a generated electronics catalog (delete the ElectronicsGen products to re-seed).');
            return 1;
        }

        $warehouses = DB::table('warehouses')->where('company_id', $company)->pluck('id')->all();
        $unitId = $this->getOrCreateUnit($company, $dry);

        $COL3 = ['Black', 'Blue', 'White'];
        $COLW = ['Black', 'Silver', 'Rose Gold'];
        // [section, name, basePrice, dim1 = [[label, priceDelta], ...] (or [] = none), dim2 = colors (or [])]
        $S256 = [['64GB', 0], ['128GB', 6000], ['256GB', 15000]];
        $S128 = [['128GB', 0], ['256GB', 9000]];
        $defs = [
            ['Mobiles', 'Infinix Hot 40', 38000, $S128, $COL3],
            ['Mobiles', 'Tecno Spark 20', 34000, $S128, $COL3],
            ['Mobiles', 'Xiaomi Redmi Note 13', 54000, $S256, $COL3],
            ['Mobiles', 'Realme C67', 46000, $S256, $COL3],
            ['Mobiles', 'Vivo Y28', 44000, $S256, $COL3],
            ['Mobiles', 'Oppo A60', 49000, $S256, $COL3],
            ['Mobiles', 'Samsung Galaxy A15', 52000, $S256, $COL3],
            ['Mobiles', 'Samsung Galaxy A25 5G', 72000, $S256, $COL3],
            ['Mobiles', 'itel P55 5G', 28000, $S128, $COL3],
            ['Mobiles', 'Infinix Note 40', 58000, $S256, $COL3],
            ['Laptops', 'HP 250 G9 Laptop', 95000, [['Core i3 / 8GB / 512GB', 0], ['Core i5 / 8GB / 512GB', 32000], ['Core i7 / 16GB / 512GB', 78000]], ['Silver']],
            ['Laptops', 'Lenovo IdeaPad Slim 3', 98000, [['Core i3 / 8GB / 512GB', 0], ['Core i5 / 16GB / 512GB', 40000], ['Core i7 / 16GB / 1TB', 85000]], ['Grey']],
            ['Laptops', 'Dell Inspiron 15', 105000, [['Core i3 / 8GB / 512GB', 0], ['Core i5 / 8GB / 512GB', 35000], ['Core i7 / 16GB / 512GB', 82000]], ['Silver']],
            ['Laptops', 'Asus VivoBook 15', 99000, [['Core i3 / 8GB / 512GB', 0], ['Core i5 / 16GB / 512GB', 38000]], ['Silver', 'Blue']],
            ['Laptops', 'Acer Aspire 3', 88000, [['Core i3 / 8GB / 256GB', 0], ['Core i5 / 8GB / 512GB', 34000]], ['Black']],
            ['TVs', 'TCL LED Smart TV', 45000, [['32 inch', 0], ['43 inch', 25000], ['55 inch', 70000], ['65 inch', 135000]], []],
            ['TVs', 'Haier Google TV', 48000, [['32 inch', 0], ['43 inch', 27000], ['55 inch', 75000]], []],
            ['TVs', 'Samsung Crystal UHD', 85000, [['43 inch', 0], ['55 inch', 55000], ['65 inch', 130000]], []],
            ['TVs', 'Sony Bravia', 110000, [['43 inch', 0], ['55 inch', 65000], ['65 inch', 150000]], []],
            ['TVs', 'Ecostar LED TV', 32000, [['32 inch', 0], ['43 inch', 22000]], []],
            ['Audio', 'Wireless Earbuds', 4500, [], $COL3],
            ['Audio', 'Bluetooth Headphones', 6500, [], $COL3],
            ['Audio', 'Portable Bluetooth Speaker', 5500, [['Mini', 0], ['Large', 4000]], $COL3],
            ['Audio', 'Neckband Earphones', 3200, [], $COL3],
            ['Audio', 'Soundbar 2.1', 18000, [], ['Black']],
            ['Accessories', 'Power Bank', 3500, [['10000mAh', 0], ['20000mAh', 1800]], ['Black', 'White']],
            ['Accessories', 'Fast Charger', 2200, [['25W', 0], ['45W', 1500]], []],
            ['Accessories', 'USB-C Cable', 700, [['1m', 0], ['2m', 300]], []],
            ['Accessories', 'Memory Card', 1800, [['64GB', 0], ['128GB', 1500], ['256GB', 4000]], []],
            ['Accessories', 'Phone Case', 900, [], ['Black', 'Blue', 'Clear']],
            ['Accessories', 'Screen Protector', 500, [], []],
            ['Wearables', 'Smart Watch', 9500, [], $COLW],
            ['Wearables', 'Fitness Band', 4200, [], ['Black', 'Blue']],
            ['Appliances', 'Electric Kettle', 4800, [['1.7L', 0]], ['Black', 'Steel']],
            ['Appliances', 'Air Fryer', 16000, [['4L', 0], ['6L', 5000]], ['Black']],
            ['Appliances', 'Microwave Oven', 24000, [['23L', 0], ['30L', 8000]], ['Silver']],
            ['Appliances', 'Hand Blender', 5500, [], ['White']],
            ['Appliances', 'Steam Iron', 4200, [], ['Blue', 'Purple']],
        ];

        $cats = [];
        foreach (array_unique(array_column($defs, 0)) as $sec) {
            $cats[$sec] = $dry ? 0 : $this->getOrCreateCat($company, $sec);
        }

        $prods = 0; $vars = 0; $now = now();
        foreach ($defs as [$section, $name, $base, $dim1, $dim2]) {
            $combos = [];
            $d1 = $dim1 ?: [['', 0]];
            foreach ($d1 as [$l1, $delta]) {
                foreach (($dim2 ?: ['']) as $c) {
                    $label = trim($l1 . ($l1 !== '' && $c !== '' ? ' / ' : '') . $c);
                    if ($label === '') $label = 'Standard';
                    $combos[] = [$label, $base + $delta];
                }
            }
            if ($dry) { $prods++; $vars += count($combos); continue; }

            DB::transaction(function () use ($company, $cats, $section, $name, $base, $combos, $unitId, $warehouses, $stock, $now, &$prods, &$vars) {
                $pid = DB::table('products')->insertGetId([
                    'code' => $this->ean13(), 'Type_barcode' => 'EAN13', 'name' => mb_substr($name, 0, 190),
                    'cost' => (int) floor($base * 0.85), 'price' => $base, 'category_id' => $cats[$section], 'brand_id' => null,
                    'unit_id' => $unitId, 'unit_sale_id' => $unitId, 'unit_purchase_id' => $unitId,
                    'TaxNet' => 0, 'tax_method' => '1',
                    'note' => 'Section: ' . $section . ' | Generated electronics catalog | ElectronicsGen',
                    'stock_alert' => 0, 'is_variant' => 1, 'is_active' => 1, 'type' => 'is_single',
                    'company_id' => $company, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $prods++;
                foreach ($combos as [$label, $price]) {
                    $vid = DB::table('product_variants')->insertGetId([
                        'product_id' => $pid, 'name' => $label, 'cost' => (int) floor($price * 0.85), 'price' => $price,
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
        // Company-scoped body so generated codes never collide across shops/seeds:
        // "2" + company(3) + counter(8) = 12 digits, + EAN-13 check digit.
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
