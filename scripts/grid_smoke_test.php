<?php
/**
 * Smoke test for the Excel-like product grid → ProductImportService path (test-pos only).
 * Builds grid rows (one simple product, one variant product) exactly as ProductsController@grid_bulk
 * marshals them, runs the shared engine dry-run then commit, and asserts products were created.
 *
 *   DB_DATABASE=test-pos C:/xampp/php/php.exe scripts/grid_smoke_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\ProductImportService;
use App\Models\Product;
use Illuminate\Support\Facades\Auth;

function out($s){ fwrite(STDOUT, $s . "\n"); }
$fails = 0;
function check($label,$cond,&$fails){ out(($cond?'  PASS  ':'  FAIL  ').$label); if(!$cond)$fails++; }

$COMPANY = 1; $WH = 3; $UNIT = 'pc'; $CAT = 'pprc';
$u = App\Models\User::where('is_super_admin',1)->orderBy('id')->first();
Auth::login($u);
app()->instance('currentCompany', App\Models\Company::find($COMPANY));
out("Acting company={$COMPANY}");

$ts = substr((string) time(), -6);
$codeA = 'GRIDA'.$ts; $codeV = 'GRIDV'.$ts;

// Grid rows exactly as the frontend sends (field => value objects).
$rows = [
  ['name'=>'Grid Test A '.$ts, 'code'=>$codeA, 'category'=>$CAT, 'unit'=>$UNIT, 'cost'=>'10', 'price'=>'20', 'stock'=>'5', 'tax_method'=>'1'],
  ['name'=>'Grid Test V '.$ts, 'code'=>$codeV, 'category'=>$CAT, 'unit'=>$UNIT, 'tax_method'=>'1',
   'variants'=>'Red:10:20:'.$codeV.'-R:3|Blue:11:21:'.$codeV.'-B:2'],
];

// --- marshal into positional rows + fixed mapping (mirror of grid_bulk) ---
$fields  = ProductImportService::targetFields();
$mapping = [];
foreach ($fields as $i=>$f) $mapping[$f] = $i;
$data = [];
foreach ($rows as $r) { $row=[]; foreach($fields as $f){ $v=$r[$f]??''; $row[]=is_array($v)?'':(string)$v; } $data[]=$row; }

$opts = ['mode'=>'create','match_key'=>'code','stock_mode'=>'set','warehouse_id'=>$WH,'create_missing_masters'=>true,'company_id'=>$COMPANY];

out("--- DRY RUN (Check) ---");
$svc = new ProductImportService($opts);
$dry = $svc->run($data, $mapping, true);
out("  summary: ".json_encode($dry['summary']));
foreach($dry['rows'] as $r){ if($r['status']==='error') out("   err line {$r['line']}: ".json_encode($r['messages']??[])); }
check('dry-run: 2 create, 0 error', $dry['summary']['create']===2 && $dry['summary']['error']===0, $fails);

out("--- COMMIT (Save) ---");
$svc2 = new ProductImportService($opts);
$res = $svc2->run($data, $mapping, false);
out("  summary: ".json_encode($res['summary']));
check('commit: 2 created', $res['summary']['create']===2 && $res['summary']['error']===0, $fails);

$pA = Product::where('code',$codeA)->where('company_id',$COMPANY)->first();
$pV = Product::where('code',$codeV)->where('company_id',$COMPANY)->first();
check('simple product exists + price 20', $pA && abs(($pA->price)-20)<0.01, $fails);
check('variant product exists + is_variant', $pV && $pV->is_variant==1, $fails);
if ($pV) {
  $vc = App\Models\ProductVariant::where('product_id',$pV->id)->whereNull('deleted_at')->count();
  check('variant product has 2 variants', $vc===2, $fails);
}
$stockA = (float) App\Models\product_warehouse::where('warehouse_id',$WH)->where('product_id',optional($pA)->id)->whereNull('product_variant_id')->value('qte');
check('simple product stock set to 5', abs($stockA-5)<0.01, $fails);

out("\nRESULT: ".($fails===0?'ALL PASS ✅':"$fails FAIL ❌"));
exit($fails===0?0:1);
