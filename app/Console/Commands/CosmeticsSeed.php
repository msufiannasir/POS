<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Generate a realistic COSMETICS catalog (with variants) for ONE shop.
 *
 * Variants are shade/color × size (e.g. "Classic Red", "Medium / 100ml", "Black"). Each variant
 * gets a generated valid EAN-13 barcode (company-scoped so codes never collide across shops) and a
 * price that scales with the size tier. Tagged `CosmeticsGen` for rollback.
 *
 *   php artisan cosmetics:seed {company} [--stock=50] [--dry-run]
 */
class CosmeticsSeed extends Command
{
    protected $signature = 'cosmetics:seed {company} {--stock=50} {--dry-run}';
    protected $description = 'Generate a cosmetics catalog with variants for a shop.';

    private $barcodeCounter = 1;
    private $company = 0;

    public function handle()
    {
        $company = (int) $this->argument('company');
        $this->company = $company;
        $stock = (int) $this->option('stock');
        $dry   = (bool) $this->option('dry-run');

        if (!DB::table('companies')->where('id', $company)->exists()) { $this->error("Company #$company not found."); return 1; }
        if (DB::table('products')->where('company_id', $company)->where('note', 'like', '%CosmeticsGen%')->exists()) {
            $this->error('This shop already has a generated cosmetics catalog (delete the CosmeticsGen products to re-seed).');
            return 1;
        }

        $warehouses = DB::table('warehouses')->where('company_id', $company)->pluck('id')->all();
        $unitId = $this->getOrCreateUnit($company, $dry);

        $LIP  = ['Classic Red', 'Pink Blush', 'Nude Beige', 'Coral', 'Berry', 'Mauve'];
        $SKIN = ['Fair', 'Light', 'Medium', 'Tan', 'Deep'];
        $NAIL = ['Red', 'Pink', 'Nude', 'Black', 'Blue', 'Maroon'];
        // [section, name, basePrice, dim1 = [[label,delta]...] (or []=none), dim2 = shades/colors (or [])]
        $defs = [
            ['Makeup', 'Lipstick', 450, [], $LIP],
            ['Makeup', 'Matte Liquid Lipstick', 650, [], $LIP],
            ['Makeup', 'Lip Gloss', 350, [], ['Clear', 'Pink', 'Peach', 'Red']],
            ['Makeup', 'Lip Liner', 300, [], ['Nude', 'Red', 'Brown']],
            ['Makeup', 'Foundation', 900, [], $SKIN],
            ['Makeup', 'Compact Powder', 550, [], ['Fair', 'Natural', 'Beige']],
            ['Makeup', 'Concealer', 500, [], ['Fair', 'Light', 'Medium']],
            ['Makeup', 'Blush On', 480, [], ['Peach', 'Rose', 'Coral']],
            ['Makeup', 'Highlighter', 600, [], ['Gold', 'Champagne', 'Pink']],
            ['Makeup', 'Eyeshadow Palette', 850, [['9 Shades', 0], ['12 Shades', 400], ['18 Shades', 950]], []],
            ['Makeup', 'Kajal', 250, [], ['Black', 'Brown']],
            ['Makeup', 'Eyeliner', 300, [], ['Black', 'Brown']],
            ['Makeup', 'Mascara', 450, [], []],
            ['Makeup', 'Eyebrow Pencil', 220, [], ['Black', 'Brown', 'Grey']],
            ['Makeup', 'Nail Polish', 180, [], $NAIL],
            ['Makeup', 'Makeup Primer', 650, [], []],
            ['Makeup', 'Setting Spray', 700, [], []],
            ['Skincare', 'Face Wash', 350, [['100ml', 0], ['200ml', 150]], []],
            ['Skincare', 'Moisturizer', 500, [['50ml', 0], ['100ml', 200]], []],
            ['Skincare', 'Sunscreen SPF 50', 650, [['50ml', 0], ['100ml', 250]], []],
            ['Skincare', 'Face Serum', 900, [['30ml', 0]], ['Vitamin C', 'Hyaluronic', 'Niacinamide']],
            ['Skincare', 'Face Scrub', 400, [['100ml', 0], ['200ml', 150]], []],
            ['Skincare', 'Face Mask', 250, [], ['Charcoal', 'Clay', 'Gold']],
            ['Skincare', 'Toner', 450, [['100ml', 0], ['200ml', 180]], []],
            ['Fragrance', 'Body Spray', 450, [], ['Floral', 'Musk', 'Fresh', 'Citrus']],
            ['Fragrance', 'Perfume', 1800, [['50ml', 0], ['100ml', 900]], ['Her', 'Him']],
            ['Fragrance', 'Roll-On Deodorant', 300, [], ['Floral', 'Fresh']],
            ['Fragrance', 'Mist', 550, [], ['Rose', 'Vanilla', 'Ocean']],
            ['Haircare', 'Shampoo', 400, [['200ml', 0], ['400ml', 250]], []],
            ['Haircare', 'Conditioner', 420, [['200ml', 0], ['400ml', 250]], []],
            ['Haircare', 'Hair Oil', 350, [['100ml', 0], ['200ml', 180]], []],
            ['Haircare', 'Hair Serum', 550, [['50ml', 0], ['100ml', 250]], []],
            ['Haircare', 'Hair Color', 400, [], ['Black', 'Brown', 'Burgundy', 'Golden']],
            ['Accessories', 'Makeup Brush Set', 800, [['5 pcs', 0], ['12 pcs', 700]], []],
            ['Accessories', 'Makeup Sponge', 200, [], ['Pink', 'Orange']],
            ['Accessories', 'Makeup Remover', 350, [['100ml', 0], ['200ml', 150]], []],
            ['Accessories', 'Cotton Pads', 150, [['100 pcs', 0]], []],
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
                    'note' => 'Section: ' . $section . ' | Generated cosmetics catalog | CosmeticsGen',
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
