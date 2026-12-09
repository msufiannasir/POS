<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Generate a realistic CLOTHING catalog (with size/color variants) for ONE shop.
 *
 * There is no open public clothing-with-barcodes dataset (clothing barcodes are retailer-private),
 * so this synthesises a sensible starter catalog: garment styles (Men/Women/Kids) each as a variant
 * product, with color × size variants that each carry a generated, valid EAN-13 barcode (prefix 20 =
 * the in-store/restricted range) so they're scannable once the shop prints labels. Random prices,
 * configurable stock. Tagged `ClothingGen` in the note for rollback; skips a shop that already has it.
 *
 *   php artisan clothing:seed {company} [--stock=100] [--colors=4] [--dry-run]
 */
class ClothingSeed extends Command
{
    protected $signature = 'clothing:seed {company} {--stock=100} {--colors=4} {--dry-run}';
    protected $description = 'Generate a clothing catalog with size/color variants for a shop.';

    private $barcodeCounter = 1;

    public function handle()
    {
        $company = (int) $this->argument('company');
        $stock   = (int) $this->option('stock');
        $nColors = max(2, min(8, (int) $this->option('colors')));
        $dry     = (bool) $this->option('dry-run');

        if (!DB::table('companies')->where('id', $company)->exists()) { $this->error("Company #$company not found."); return 1; }
        if (DB::table('products')->where('company_id', $company)->where('note', 'like', '%ClothingGen%')->exists()) {
            $this->error('This shop already has a generated clothing catalog — nothing to do (delete the ClothingGen products to re-seed).');
            return 1;
        }

        $warehouses = DB::table('warehouses')->where('company_id', $company)->pluck('id')->all();
        $unitId = $this->getOrCreateUnit($company, $dry);
        $cats = [
            'Men'   => $dry ? 0 : $this->getOrCreateCat($company, 'Men'),
            'Women' => $dry ? 0 : $this->getOrCreateCat($company, 'Women'),
            'Kids'  => $dry ? 0 : $this->getOrCreateCat($company, 'Kids'),
        ];

        $palette = ['Black', 'White', 'Navy', 'Blue', 'Grey', 'Red', 'Maroon', 'Green', 'Beige', 'Pink'];
        $S6  = ['XS', 'S', 'M', 'L', 'XL', 'XXL'];
        $S4  = ['S', 'M', 'L', 'XL'];
        $NUM = ['30', '32', '34', '36', '38'];
        $KID = ['2-3Y', '4-5Y', '6-7Y', '8-9Y', '10-11Y'];

        // [section, style name, sizes, [priceMin, priceMax]]
        $styles = [
            ['Men', "Men's Cotton T-Shirt", $S6, [600, 1400]],
            ['Men', "Men's Polo Shirt", $S6, [900, 1900]],
            ['Men', "Men's Graphic T-Shirt", $S6, [700, 1500]],
            ['Men', "Men's Formal Dress Shirt", $S6, [1400, 2800]],
            ['Men', "Men's Casual Check Shirt", $S6, [1200, 2400]],
            ['Men', "Men's Denim Jacket", $S4, [2800, 5500]],
            ['Men', "Men's Pullover Hoodie", $S6, [1800, 3500]],
            ['Men', "Men's Knit Sweater", $S6, [1600, 3200]],
            ['Men', "Men's Slim-Fit Jeans", $NUM, [1800, 3800]],
            ['Men', "Men's Straight Jeans", $NUM, [1800, 3800]],
            ['Men', "Men's Chino Trousers", $NUM, [1600, 3400]],
            ['Men', "Men's Formal Trousers", $NUM, [1800, 3600]],
            ['Men', "Men's Cargo Shorts", $S4, [1000, 2200]],
            ['Men', "Men's Cotton Kurta", $S6, [1500, 3800]],
            ['Men', "Men's Wash-n-Wear Shalwar Kameez", $S6, [2200, 5000]],
            ['Men', "Men's Waistcoat", $S4, [2000, 4500]],
            ['Women', "Women's Lawn Kurta", $S6, [1200, 3200]],
            ['Women', "Women's Embroidered Kurta", $S6, [2000, 5500]],
            ['Women', "Women's Printed Lawn Suit (3pc)", $S6, [2800, 7000]],
            ['Women', "Women's Cotton Shalwar Kameez", $S6, [2000, 4800]],
            ['Women', "Women's Chiffon Maxi Dress", $S4, [2500, 6000]],
            ['Women', "Women's Casual T-Shirt", $S6, [600, 1400]],
            ['Women', "Women's High-Waist Jeans", $NUM, [1900, 3900]],
            ['Women', "Women's Trousers", $S4, [1400, 3000]],
            ['Women', "Women's A-Line Skirt", $S4, [1500, 3200]],
            ['Women', "Women's Knit Cardigan", $S4, [1800, 3800]],
            ['Women', "Women's Abaya", $S4, [2500, 6500]],
            ['Women', "Women's Printed Blouse", $S6, [1200, 2600]],
            ['Women', "Women's Georgette Top", $S6, [1000, 2400]],
            ['Kids', "Boys T-Shirt", $KID, [400, 1100]],
            ['Kids', "Boys Jeans", $KID, [900, 1900]],
            ['Kids', "Boys Check Shirt", $KID, [800, 1700]],
            ['Kids', "Girls Frock", $KID, [900, 2400]],
            ['Kids', "Girls Leggings", $KID, [400, 1000]],
            ['Kids', "Kids Hoodie", $KID, [1000, 2200]],
        ];

        $prods = 0; $vars = 0; $now = now();
        foreach ($styles as $idx => [$section, $name, $sizes, $range]) {
            $colors = array_slice($palette, $idx % 3, $nColors);   // rotate the palette per style
            if (count($colors) < $nColors) $colors = array_slice($palette, 0, $nColors);
            $price = $this->roundTo(mt_rand($range[0], $range[1]), 50);
            $cost  = (int) floor($price * 0.7);

            if ($dry) { $prods++; $vars += count($colors) * count($sizes); continue; }

            DB::transaction(function () use ($company, $cats, $section, $name, $sizes, $colors, $price, $cost, $unitId, $warehouses, $stock, $now, &$prods, &$vars) {
                $pid = DB::table('products')->insertGetId([
                    'code' => $this->ean13(), 'Type_barcode' => 'EAN13', 'name' => mb_substr($name, 0, 190),
                    'cost' => $cost, 'price' => $price, 'category_id' => $cats[$section], 'brand_id' => null,
                    'unit_id' => $unitId, 'unit_sale_id' => $unitId, 'unit_purchase_id' => $unitId,
                    'TaxNet' => 0, 'tax_method' => '1',
                    'note' => 'Section: ' . $section . ' | Generated clothing catalog | ClothingGen',
                    'stock_alert' => 0, 'is_variant' => 1, 'is_active' => 1, 'type' => 'is_single',
                    'company_id' => $company, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $prods++;
                foreach ($colors as $color) {
                    foreach ($sizes as $size) {
                        $vid = DB::table('product_variants')->insertGetId([
                            'product_id' => $pid, 'name' => $color . ' / ' . $size,
                            'cost' => $cost, 'price' => $price, 'code' => $this->ean13(),
                            'image' => 'no-image.png', 'qty' => 0, 'company_id' => $company,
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
                }
            });
            $this->output->write('.');
        }
        $this->newLine();
        $this->info(($dry ? '[DRY] would create ' : 'Created ') . "$prods styles + $vars variants.");
        return 0;
    }

    /** Next sequential, valid EAN-13 barcode (prefix 20 = in-store range). */
    private function ean13(): string
    {
        $body = '20' . str_pad((string) $this->barcodeCounter++, 10, '0', STR_PAD_LEFT);   // 12 digits
        $sum = 0;
        for ($i = 0; $i < 12; $i++) { $sum += ((int) $body[$i]) * (($i % 2 === 0) ? 1 : 3); }
        return $body . ((10 - ($sum % 10)) % 10);
    }

    private function roundTo(int $n, int $to): int { return (int) (round($n / $to) * $to); }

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
