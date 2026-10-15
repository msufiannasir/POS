<?php
/**
 * One-off: import the single-tenant dump (loaded in elite_import_tmp) into
 * elite_pos as company_id = 21, with full primary-key remapping.
 * LOCAL ONLY. Wrapped in a single transaction — rolls back entirely on error.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

// --- config ---------------------------------------------------------------
$CO            = 21;   // target company
$USER          = 29;   // company 21's admin user (all user_id refs -> this)
$DEF_CLIENT    = 34;   // company 21's default walk-in client (NOT NULL fallback)
$SRC_NAME      = 'elite_import_tmp';

config(['database.connections.tmpsrc' => array_merge(
    config('database.connections.mysql'),
    ['database' => $SRC_NAME, 'password' => '']
)]);
$SRC = DB::connection('tmpsrc');
$DST = DB::connection('mysql');

// table => [ col => mapName | 'USER' ]   (fk remaps)
$plan = [
    'units'                => [],
    'categories'           => [],
    'brands'               => ['category_id' => 'categories'],
    'brand_category'       => ['brand_id' => 'brands', 'category_id' => 'categories'],
    'warehouses'           => [],
    'accounts'             => [],
    'clients'              => [],
    'providers'            => [],
    'products'             => ['category_id' => 'categories', 'brand_id' => 'brands', 'unit_id' => 'units', 'unit_sale_id' => 'units', 'unit_purchase_id' => 'units'],
    'product_variants'     => ['product_id' => 'products'],
    'product_warehouse'    => ['product_id' => 'products', 'warehouse_id' => 'warehouses', 'product_variant_id' => 'product_variants'],
    'sales'                => ['user_id' => 'USER', 'client_id' => 'clients', 'warehouse_id' => 'warehouses'],
    'sale_details'         => ['sale_id' => 'sales', 'product_id' => 'products', 'product_variant_id' => 'product_variants', 'sale_unit_id' => 'units'],
    'payment_sales'        => ['user_id' => 'USER', 'sale_id' => 'sales', 'account_id' => 'accounts'],
    'sale_returns'         => ['user_id' => 'USER', 'sale_id' => 'sales', 'client_id' => 'clients', 'warehouse_id' => 'warehouses'],
    'sale_return_details'  => ['sale_return_id' => 'sale_returns', 'product_id' => 'products', 'product_variant_id' => 'product_variants', 'sale_unit_id' => 'units'],
    'payment_sale_returns' => ['user_id' => 'USER', 'sale_return_id' => 'sale_returns', 'account_id' => 'accounts'],
    'purchases'            => ['user_id' => 'USER', 'provider_id' => 'providers', 'warehouse_id' => 'warehouses'],
    'purchase_details'     => ['purchase_id' => 'purchases', 'product_id' => 'products', 'product_variant_id' => 'product_variants', 'purchase_unit_id' => 'units'],
    'payment_purchases'    => ['user_id' => 'USER', 'purchase_id' => 'purchases', 'account_id' => 'accounts'],
    'adjustments'          => ['user_id' => 'USER', 'warehouse_id' => 'warehouses'],
    'adjustment_details'   => ['adjustment_id' => 'adjustments', 'product_id' => 'products', 'product_variant_id' => 'product_variants'],
    'quotations'           => ['user_id' => 'USER', 'client_id' => 'clients', 'warehouse_id' => 'warehouses'],
    'quotation_details'    => ['quotation_id' => 'quotations', 'product_id' => 'products', 'product_variant_id' => 'product_variants', 'sale_unit_id' => 'units'],
    'count_stock'          => ['user_id' => 'USER', 'warehouse_id' => 'warehouses'],
];
// tables that produce an id-map used by children
$needMap = ['units','categories','brands','warehouses','accounts','clients','providers','products','product_variants','sales','sale_returns','purchases','adjustments','quotations'];
// NOT NULL client/warehouse/category/provider fallbacks
$maps = [];
$warn = [];

// helper: target insertable columns (exclude generated + id)
function targetCols($DST, $t) {
    $rows = $DST->select("SHOW COLUMNS FROM `$t`");
    $out = [];
    foreach ($rows as $r) {
        if ($r->Field === 'id') continue;
        if (stripos($r->Extra, 'GENERATED') !== false) continue; // e.g. code_active
        $out[$r->Field] = true;
    }
    return $out;
}

$DST->statement('SET FOREIGN_KEY_CHECKS=0');
$DST->beginTransaction();
try {
    foreach ($plan as $table => $fks) {
        $tcols   = targetCols($DST, $table);
        $srcRows = $SRC->table($table)->get();
        $firstWh = !empty($maps['warehouses']) ? reset($maps['warehouses']) : 51;
        $firstCat= !empty($maps['categories']) ? reset($maps['categories']) : null;
        $firstProv= !empty($maps['providers']) ? reset($maps['providers']) : null;
        $n = 0; $skipped = 0;

        foreach ($srcRows as $row) {
            $src = (array) $row;
            $oldId = $src['id'] ?? null;
            $ins = [];
            foreach ($src as $col => $val) {
                if ($col === 'id') continue;
                if (!isset($tcols[$col])) continue;
                $ins[$col] = $val;
            }
            // fk remaps
            $dropRow = false;
            foreach ($fks as $col => $mapName) {
                if (!array_key_exists($col, $ins)) continue;
                $old = $ins[$col];
                if ($mapName === 'USER') { $ins[$col] = $USER; continue; }
                if ($old === null || $old === 0 || $old === '0' || $old === '') { $ins[$col] = null; continue; }
                $new = $maps[$mapName][$old] ?? null;
                if ($new === null) {
                    // referenced parent not found
                    if (in_array($table, ['sale_details','sale_return_details','purchase_details','adjustment_details','quotation_details','product_warehouse']) && in_array($col, ['sale_id','sale_return_id','purchase_id','adjustment_id','quotation_id','product_id'])) {
                        $dropRow = true; break; // essential parent missing -> drop line
                    }
                    $ins[$col] = null; // nullable fk
                }
                else $ins[$col] = $new;
            }
            if ($dropRow) { $skipped++; continue; }

            // NOT NULL fallbacks
            if (array_key_exists('warehouse_id', $ins) && $ins['warehouse_id'] === null) $ins['warehouse_id'] = $firstWh;
            if (in_array($table, ['sales','sale_returns','quotations']) && (($ins['client_id'] ?? null) === null)) $ins['client_id'] = $DEF_CLIENT;
            if ($table === 'products' && (($ins['category_id'] ?? null) === null) && $firstCat) $ins['category_id'] = $firstCat;
            if ($table === 'purchases' && (($ins['provider_id'] ?? null) === null) && $firstProv) $ins['provider_id'] = $firstProv;

            $ins['company_id'] = $CO;

            $newId = $DST->table($table)->insertGetId($ins);
            if (in_array($table, $needMap)) $maps[$table][$oldId] = $newId;
            $n++;
        }
        $msg = sprintf('%-22s imported %5d%s', $table, $n, $skipped ? "  (skipped $skipped)" : '');
        echo $msg . PHP_EOL;
        if ($skipped) $warn[] = "$table: skipped $skipped rows (missing parent)";
    }

    // fix units.base_unit self-reference
    $fixed = 0;
    foreach ($SRC->table('units')->get() as $u) {
        $base = $u->base_unit ?? null;
        if ($base && isset($maps['units'][$u->id]) && isset($maps['units'][$base])) {
            $DST->table('units')->where('id', $maps['units'][$u->id])->update(['base_unit' => $maps['units'][$base]]);
            $fixed++;
        }
    }
    echo "units.base_unit self-refs fixed: $fixed" . PHP_EOL;

    $DST->commit();
    $DST->statement('SET FOREIGN_KEY_CHECKS=1');
    echo PHP_EOL . "=== COMMITTED ===" . PHP_EOL;
    if ($warn) { echo "WARNINGS:" . PHP_EOL; foreach ($warn as $w) echo "  - $w" . PHP_EOL; }
} catch (\Throwable $e) {
    $DST->rollBack();
    $DST->statement('SET FOREIGN_KEY_CHECKS=1');
    echo PHP_EOL . "!!! ROLLED BACK — nothing imported. Error:" . PHP_EOL;
    echo $e->getMessage() . PHP_EOL;
    echo "at " . $e->getFile() . ':' . $e->getLine() . PHP_EOL;
    exit(1);
}
