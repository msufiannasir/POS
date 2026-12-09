<?php
/**
 * Smoke test for the Excel Import/Export feature (test-pos only).
 *   - engine persists mapped custom-attribute columns (create + update/merge)
 *   - ProductsExport emits every field + attribute columns + computed finals + variants
 *
 *   DB_DATABASE=test-pos C:/xampp/php/php.exe scripts/excel_io_smoke_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\ProductImportService;
use App\Exports\ProductsExport;
use App\Models\Product;
use App\Models\ProductAttributeDef;
use Illuminate\Support\Facades\Auth;

function out($s){ fwrite(STDOUT, $s . "\n"); }
$fails = 0;
function check($label,$cond,&$fails){ out(($cond?'  PASS  ':'  FAIL  ').$label); if(!$cond)$fails++; }

$COMPANY = 1; $WH = 3; $UNIT = 'pc'; $CAT = 'pprc';
$u = App\Models\User::where('is_super_admin',1)->orderBy('id')->first();
Auth::login($u);
app()->instance('currentCompany', App\Models\Company::find($COMPANY));
out("Acting company={$COMPANY}");

// Ensure a "Warranty" attribute def exists for this company.
if (!ProductAttributeDef::where('company_id',$COMPANY)->where('name','Warranty')->exists()) {
    ProductAttributeDef::create(['company_id'=>$COMPANY,'name'=>'Warranty','position'=>99]);
}
$attrNames = ProductAttributeDef::orderBy('position')->orderBy('id')->pluck('name')->toArray();

$ts = substr((string) time(), -6);
$code = 'XLIO'.$ts;

// Engine run with an attr:Warranty column mapped.
$fields  = ProductImportService::targetFields();
$mapping = [];
foreach ($fields as $i=>$f) $mapping[$f] = $i;
$attrCol = count($fields);              // put the attribute value in the next column
$mapping['attr:Warranty'] = $attrCol;

$row = [];
foreach ($fields as $f) {
    $v = ['name'=>'XL IO '.$ts,'code'=>$code,'category'=>$CAT,'unit'=>$UNIT,'cost'=>'100','price'=>'150',
          'default_discount'=>'10','default_discount_type'=>'percent','cost_discount'=>'5','cost_discount_type'=>'amount'][$f] ?? '';
    $row[] = (string) $v;
}
$row[$attrCol] = '2 years';
$data = [$row];

$opts = ['mode'=>'upsert','match_key'=>'code','stock_mode'=>'set','warehouse_id'=>$WH,
         'create_missing_masters'=>true,'company_id'=>$COMPANY,'attribute_names'=>$attrNames];

out("--- COMMIT (create w/ attribute) ---");
$res = (new ProductImportService($opts))->run($data, $mapping, false);
out("  summary: ".json_encode($res['summary']));
foreach($res['rows'] as $r){ if($r['status']==='error') out("   err: ".json_encode($r['messages']??[])); }
check('created 1, no error', $res['summary']['create']===1 && $res['summary']['error']===0, $fails);

$p = Product::where('code',$code)->where('company_id',$COMPANY)->first();
check('product exists', (bool)$p, $fails);
check('Warranty attribute saved = "2 years"', $p && is_array($p->attributes) && ($p->attributes['Warranty']??null)==='2 years', $fails);

// Update run: change Warranty, keep everything else — merge should overwrite just that key.
$row2 = $row; $row2[$attrCol] = '3 years';
$res2 = (new ProductImportService($opts))->run([$row2], $mapping, false);
check('update 1, no error', $res2['summary']['update']===1 && $res2['summary']['error']===0, $fails);
$p->refresh();
check('Warranty merged to "3 years"', ($p->attributes['Warranty']??null)==='3 years', $fails);

// Export: the created product must come out with attr column + computed finals + discount types.
out("--- EXPORT ---");
$export = new ProductsExport(['warehouse_id'=>$WH,'ids'=>[$p->id]]);
$headings = $export->headings();
$rows = $export->array();
out("  headings: ".implode(', ',$headings));
check('headings include final_cost/final_price', in_array('final_cost',$headings) && in_array('final_price',$headings), $fails);
check('headings include Warranty column', in_array('Warranty',$headings), $fails);
check('export returned the product row', count($rows)===1, $fails);
if ($rows) {
    $r = $rows[0];
    $idx = array_flip($headings);
    // final_price = 150 - 10% = 135 ; final_cost = 100 - 5 (amount) = 95
    check('final_price computed = 135', abs(((float)$r[$idx['final_price']]) - 135) < 0.01, $fails);
    check('final_cost computed = 95',  abs(((float)$r[$idx['final_cost']]) - 95) < 0.01, $fails);
    check('exported Warranty = "3 years"', (string)$r[$idx['Warranty']] === '3 years', $fails);
    check('exported code matches', (string)$r[$idx['code']] === $code, $fails);
}

out("\nRESULT: ".($fails===0?'ALL PASS':"$fails FAIL"));
exit($fails===0?0:1);
