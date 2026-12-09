<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Generate a realistic OIL + AUTO-PARTS catalog (bike + car) for ONE shop.
 *
 * Covers: engine oils (car + bike, by grade, pack-size variants), gear/ATF/brake/coolant/grease,
 * batteries (Ah variants), spark plugs, generic consumables, and MODEL-SPECIFIC parts for popular
 * Pakistani bikes & cars (oil/air/fuel filters, brake, clutch, chain, piston, carb, CDI, etc.).
 * Each variant gets a generated valid EAN-13 (company-scoped so codes never collide). Tagged
 * `AutoGen` for rollback. Prices are placeholders — import a real price list for exact pricing.
 *
 *   php artisan auto:seed {company} [--stock=50] [--dry-run]
 */
class AutoPartsSeed extends Command
{
    protected $signature = 'auto:seed {company} {--stock=50} {--dry-run}';
    protected $description = 'Generate an oil + bike/car auto-parts catalog for a shop.';

    private $barcodeCounter = 1;
    private $company = 0;

    public function handle()
    {
        $company = (int) $this->argument('company');
        $this->company = $company;
        $stock = (int) $this->option('stock');
        $dry   = (bool) $this->option('dry-run');

        if (!DB::table('companies')->where('id', $company)->exists()) { $this->error("Company #$company not found."); return 1; }
        if (DB::table('products')->where('company_id', $company)->where('note', 'like', '%AutoGen%')->exists()) {
            $this->error('This shop already has a generated auto-parts catalog (delete the AutoGen products to re-seed).');
            return 1;
        }

        $warehouses = DB::table('warehouses')->where('company_id', $company)->pluck('id')->all();
        if (!$warehouses && !$dry) { $this->warn('No warehouse for this shop — products will be created but with no stock rows.'); }
        $unitId = $this->getOrCreateUnit($company, $dry);

        $defs = $this->buildDefs();

        $cats = [];
        foreach (array_unique(array_column($defs, 0)) as $sec) { $cats[$sec] = $dry ? 0 : $this->getOrCreateCat($company, $sec); }

        $prods = 0; $vars = 0; $now = now();
        foreach ($defs as [$section, $name, $base, $dim1, $dim2]) {
            $combos = [];
            foreach (($dim1 ?: [['', 0]]) as [$l1, $delta]) {
                foreach (($dim2 ?: ['']) as $c) {
                    $label = trim(($c !== '' ? $c : '') . ($c !== '' && $l1 !== '' ? ' / ' : '') . $l1);
                    if ($label === '') $label = 'Standard';
                    $combos[] = [$label, max(1, $base + $delta)];
                }
            }
            if ($dry) { $prods++; $vars += count($combos); continue; }

            DB::transaction(function () use ($company, $cats, $section, $name, $base, $combos, $unitId, $warehouses, $stock, $now, &$prods, &$vars) {
                $pid = DB::table('products')->insertGetId([
                    'code' => $this->ean13(), 'Type_barcode' => 'EAN13', 'name' => mb_substr($name, 0, 190),
                    'cost' => (int) floor($base * 0.7), 'price' => $base, 'category_id' => $cats[$section], 'brand_id' => null,
                    'unit_id' => $unitId, 'unit_sale_id' => $unitId, 'unit_purchase_id' => $unitId,
                    'TaxNet' => 0, 'tax_method' => '1',
                    'note' => 'Section: ' . $section . ' | Generated oil & auto-parts catalog | AutoGen',
                    'stock_alert' => 0, 'is_variant' => 1, 'is_active' => 1, 'type' => 'is_single',
                    'company_id' => $company, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $prods++;
                foreach ($combos as [$label, $price]) {
                    $vid = DB::table('product_variants')->insertGetId([
                        'product_id' => $pid, 'name' => $label, 'cost' => (int) floor($price * 0.7), 'price' => $price,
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
            if ($prods % 50 === 0) $this->output->write('.');
        }
        $this->newLine();
        $this->info(($dry ? '[DRY] would create ' : 'Created ') . "$prods products + $vars variants.");
        return 0;
    }

    /** Build the full product list [section, name, basePrice, dim1[[label,delta]], dim2[]]. */
    private function buildDefs(): array
    {
        $defs = [];

        // ---- Engine oils: brand × grade (car), pack-size variants ----
        $oilBrands  = ['Shell Helix', 'Castrol GTX', 'Castrol Magnatec', 'Total Quartz', 'ZIC X5', 'ZIC X7', 'Caltex Havoline', 'Mobil Super', 'PSO Carient', 'Chevron Delo', 'Hi-Per', 'Kixx'];
        $carGrades  = ['5W-30', '10W-30', '10W-40', '15W-40', '20W-50'];
        foreach ($oilBrands as $b) {
            foreach ($carGrades as $g) {
                $base = mt_rand(700, 1300);
                $defs[] = ['Engine Oil - Car', "$b $g Engine Oil", $base, [['1L', 0], ['3L', (int) round($base * 2.5)], ['4L', (int) round($base * 3.3)]], []];
            }
        }
        $bikeOilBrands = ['Atlas Honda', 'Shell Advance', 'Castrol Power1', 'ZIC M5', 'Caltex', 'Suzuki Genuine', 'Yamaha Genuine'];
        $bikeGrades = ['20W-40', '20W-50', 'SAE 40'];
        foreach ($bikeOilBrands as $b) {
            foreach ($bikeGrades as $g) {
                $base = mt_rand(380, 680);
                $defs[] = ['Engine Oil - Bike', "$b $g Motorcycle Oil", $base, [['0.8L', 0], ['1L', (int) round($base * 0.25)]], []];
            }
        }

        // ---- Gear / ATF / brake / coolant / grease ----
        $fluidBrands = ['Shell', 'Castrol', 'Total', 'ZIC', 'Caltex', 'PSO'];
        $fluidTypes  = [['Gear Oil EP90', 650], ['Gear Oil 80W-90', 700], ['ATF Transmission Fluid', 900], ['Brake Fluid DOT3', 350], ['Brake Fluid DOT4', 450], ['Coolant Antifreeze', 550], ['Multipurpose Grease', 300], ['Radiator Coolant', 480]];
        foreach ($fluidBrands as $b) {
            foreach ($fluidTypes as [$t, $p]) {
                $defs[] = ['Gear & Fluids', "$b $t", $p + mt_rand(-40, 150), [['500ml', 0], ['1L', (int) round($p * 0.7)]], []];
            }
        }

        // ---- Batteries (Ah variants) ----
        foreach (['AGS', 'Exide', 'Phoenix', 'Volta', 'Osaka', 'Daewoo', 'Bridgepower'] as $b) {
            $defs[] = ['Batteries', "$b Car Battery", mt_rand(7000, 9000), [['35 Ah', 0], ['45 Ah', 2500], ['55 Ah', 4500], ['65 Ah', 7000], ['100 Ah', 14000]], []];
        }
        foreach (['AGS', 'Volta', 'Osaka', 'Phoenix'] as $b) {
            $defs[] = ['Batteries', "$b Bike Battery", mt_rand(1200, 2200), [['2.5 Ah', 0], ['4 Ah', 400], ['7 Ah', 900]], []];
        }

        // ---- Spark plugs ----
        $plugTypes = ['CPR6EA (Bike)', 'CPR7EA (Bike)', 'BPR6ES', 'IZFR6K Iridium', 'Platinum', 'Standard Copper', 'DPR8EA', 'BKR6E'];
        foreach (['NGK', 'Denso', 'Bosch', 'Champion'] as $b) {
            foreach ($plugTypes as $t) { $defs[] = ['Spark Plugs', "$b Spark Plug $t", mt_rand(180, 1200), [], []]; }
        }

        // ---- Generic consumables ----
        $consumables = [['Wiper Blade', 450], ['Wiper Blade Set', 850], ['Headlight Bulb H4', 250], ['Headlight Bulb H7', 300], ['LED Headlight Kit', 1800], ['Indicator Bulb', 60], ['Fan Belt', 600], ['Timing Belt (Generic)', 1200], ['Horn 12V', 500], ['Air Freshener', 150], ['Microfiber Cloth', 200], ['Car Shampoo 1L', 550], ['Engine Flush', 600], ['Chain Lube Spray', 450], ['Brake Cleaner Spray', 500], ['Silicone Spray', 400], ['Tyre Polish', 350], ['Battery Terminal', 180], ['Fuse Kit', 150], ['Jumper Cables', 1500]];
        foreach ($consumables as [$n, $p]) { $defs[] = ['Consumables', $n, $p + mt_rand(-20, 60), [], []]; }

        // ---- Car parts (model × part) ----
        $cars = ['Suzuki Mehran', 'Suzuki Alto', 'Suzuki Alto 660', 'Suzuki Cultus', 'Suzuki Wagon R', 'Suzuki Swift', 'Suzuki Bolan', 'Suzuki Ravi', 'Suzuki Khyber', 'Suzuki Margalla', 'Toyota Corolla', 'Toyota Corolla GLi', 'Toyota Corolla XLi', 'Toyota Yaris', 'Toyota Vitz', 'Toyota Hilux', 'Toyota Fortuner', 'Honda City', 'Honda Civic', 'Honda BR-V', 'Honda Vezel', 'Daihatsu Mira', 'Daihatsu Cuore', 'Kia Sportage', 'Kia Picanto', 'Hyundai Tucson', 'Changan Alsvin', 'MG HS', 'Proton Saga', 'FAW V2'];
        $carParts = ['Oil Filter', 'Air Filter', 'Fuel Filter', 'AC Cabin Filter', 'Brake Pads Front', 'Brake Shoe Rear', 'Clutch Plate', 'Pressure Plate', 'Timing Belt', 'Fan Belt', 'Radiator', 'Water Pump', 'Shock Absorber Front', 'Shock Absorber Rear', 'Headlight Assembly', 'Tail Light', 'Side Mirror', 'Engine Mounting', 'Ball Joint', 'Tie Rod End', 'CV Joint Boot', 'Wheel Bearing'];
        foreach ($cars as $car) {
            foreach ($carParts as $part) { $defs[] = ['Car Parts', "$part — $car", $this->partPrice($part, 'car'), [], []]; }
        }

        // ---- Bike parts (model × part) ----
        $bikes = ['Honda CD70', 'Honda CD70 Dream', 'Honda CG125', 'Honda CG125 Deluxe', 'Honda Pridor', 'Honda CB125F', 'Honda CB150F', 'Yamaha YBR125', 'Yamaha YBR125G', 'Yamaha YB125Z', 'Suzuki GS150', 'Suzuki GD110S', 'United US70', 'United US125', 'Road Prince RP70', 'Unique UD70', 'Super Power SP70', 'Super Star SS70', 'Metro MR70', 'Ravi Hamsafar'];
        $bikeParts = ['Oil Filter', 'Air Filter', 'Clutch Plate Set', 'Brake Shoe', 'Chain Sprocket Kit', 'Chain Set', 'Piston Kit', 'Piston Ring Set', 'Gasket Set', 'Clutch Cable', 'Brake Cable', 'Throttle Cable', 'Speedometer Cable', 'Carburetor', 'Self Motor', 'Magnet Coil', 'CDI Unit', 'Horn', 'Headlight', 'Indicator Set', 'Mirror Set', 'Side Cover Set', 'Seat', 'Petrol Tank', 'Petrol Tap', 'Kick Lever'];
        foreach ($bikes as $bike) {
            foreach ($bikeParts as $part) { $defs[] = ['Bike Parts', "$part — $bike", $this->partPrice($part, 'bike'), [], []]; }
        }

        return $defs;
    }

    /** Rough placeholder price by part type + segment (big parts cost more). */
    private function partPrice(string $part, string $seg): int
    {
        $p = strtolower($part);
        if (preg_match('/radiator|carburetor|self motor|cdi|headlight assembly|shock/', $p)) return mt_rand(2500, 8000);
        if (preg_match('/piston|clutch|pressure|water pump|bearing|cv joint|tank|seat|magnet/', $p)) return mt_rand(900, 3500);
        if (preg_match('/belt|chain|sprocket|mirror|tail light|side cover/', $p)) return mt_rand(400, 1800);
        return $seg === 'car' ? mt_rand(300, 1500) : mt_rand(120, 800);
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
            'code' => strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $name), 0, 6)) ?: 'AUTO', 'name' => $name, 'company_id' => $company,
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
