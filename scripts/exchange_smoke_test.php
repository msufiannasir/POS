<?php
/**
 * Backend smoke test for the Unified Return & Exchange endpoint (ExchangeController@store).
 * Disposable — run against test-pos only. Creates a parent sale + an exchange, asserts the
 * stock / payment / linking invariants, prints PASS/FAIL. Does NOT clean up (test-pos is throwaway).
 *
 *   DB_DATABASE=test-pos C:/xampp/php/php.exe scripts/exchange_smoke_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleReturn;
use App\Models\PaymentSale;
use App\Models\PaymentSaleReturns;
use App\Models\product_warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

function out($s){ fwrite(STDOUT, $s . "\n"); }
$fails = 0;
function check($label, $cond, &$fails){ out(($cond ? "  PASS  " : "  FAIL  ") . $label); if(!$cond) $fails++; }

$WH = 3; $COMPANY = 1;

// Use a super-admin (passes the Sales_pos / SaleReturn policies via Gate::before). The controller's
// Tenant::ensureBoundFromWarehouse() binds currentCompany from the warehouse so rows still get
// company_id; we bind it here too so the parent-sale setup rows are stamped the same way.
$user = App\Models\User::where('is_super_admin', 1)->orderBy('id')->first();
if (!$user) { out('No super-admin user — aborting.'); exit(1); }
Auth::login($user);
// SMOKE-TEST ONLY: bypass the permission Gate so this script exercises the business logic, not the
// role/permission wiring. The live endpoint still enforces Sales_pos + SaleReturn:create.
Illuminate\Support\Facades\Gate::before(fn () => true);
app()->instance('currentCompany', App\Models\Company::find($COMPANY));
out("Acting as user #{$user->id} ({$user->email}) super=" . (int)$user->is_super_admin . " bound company={$COMPANY}");

// Two in-stock products in the warehouse (A = returned, B = bought).
$stockRows = product_warehouse::whereNull('deleted_at')->where('warehouse_id', $WH)
    ->where('qte', '>=', 2)->whereNull('product_variant_id')
    ->orderBy('product_id')->limit(2)->get();
if ($stockRows->count() < 2) { out('Need 2 in-stock products — aborting.'); exit(1); }

$pA = App\Models\Product::find($stockRows[0]->product_id);
$pB = App\Models\Product::find($stockRows[1]->product_id);
// EX_SWAP=1 swaps return vs buy so we can exercise the collect (net>0) scenario too.
if (getenv('EX_SWAP')) { $tmp = $pA; $pA = $pB; $pB = $tmp; }
$saleUnitA = $pA->unit_sale_id ?: $pA->unit_id;
$saleUnitB = $pB->unit_sale_id ?: $pB->unit_id;
$priceA = (float) ($pA->price ?: 100);
$priceB = (float) ($pB->price ?: 100);

$stockA0 = (float) product_warehouse::where('warehouse_id',$WH)->where('product_id',$pA->id)->whereNull('product_variant_id')->value('qte');
$stockB0 = (float) product_warehouse::where('warehouse_id',$WH)->where('product_id',$pB->id)->whereNull('product_variant_id')->value('qte');
out("Product A #{$pA->id} price={$priceA} stock={$stockA0} | Product B #{$pB->id} price={$priceB} stock={$stockB0}");

// ---- Create a parent sale (fully paid) of 1x product A, so we can return it and the refund cap sees paid>0.
$parent = new Sale;
$parent->is_pos = 1; $parent->date = now(); $parent->Ref = 'TEST-EX-' . time();
$parent->client_id = (int) (App\Models\Client::where('company_id',$COMPANY)->value('id') ?: App\Models\Client::value('id'));
$parent->warehouse_id = $WH; $parent->GrandTotal = $priceA; $parent->paid_amount = $priceA;
$parent->statut = 'completed'; $parent->payment_statut = 'paid'; $parent->user_id = $user->id;
$parent->tax_rate=0;$parent->TaxNet=0;$parent->discount=0;$parent->shipping=0;$parent->discount_percentage=0;
$parent->save();
SaleDetail::insert([[ 'company_id'=>$parent->company_id,'date'=>now(),'sale_id'=>$parent->id,'sale_unit_id'=>$saleUnitA,
    'quantity'=>1,'product_id'=>$pA->id,'product_variant_id'=>null,'total'=>$priceA,'price'=>$priceA,
    'TaxNet'=>0,'tax_method'=>'1','discount'=>0,'discount_method'=>'2','keep_stock'=>0 ]]);
out("Parent sale #{$parent->id} created (paid {$priceA}).");

// ---- Build the exchange: return 1x A (credit R=priceA), buy 1x B (cost N=priceB), settle the net.
$R = $priceA; $N = $priceB; $net = round($N - $R, 2);
$dir = $net > 0 ? 'collect' : ($net < 0 ? 'refund' : 'none');
out("R={$R} N={$N} Net={$net} -> settlement direction: {$dir} amount " . abs($net));

$payload = [
    'client_id'    => $parent->client_id,
    'warehouse_id' => $WH,
    'sale_id'      => $parent->id,
    'date'         => now()->toDateString(),
    'return' => [ 'notes' => 'smoke', 'details' => [[
        'quantity'=>1,'Unit_price'=>$priceA,'sale_unit_id'=>$saleUnitA,'tax_percent'=>0,'tax_method'=>'1',
        'discount'=>0,'discount_Method'=>'2','product_id'=>$pA->id,'product_variant_id'=>null,
        'subtotal'=>$priceA,'imei_number'=>null,'code'=>$pA->code,
    ]]],
    'sale' => [ 'GrandTotal'=>$N,'tax_rate'=>0,'TaxNet'=>0,'tax_amount'=>0,'discount'=>0,'discount_percentage'=>0,'shipping'=>0,
        'details' => [[
            'quantity'=>1,'Unit_price'=>$priceB,'sale_unit_id'=>$saleUnitB,'tax_percent'=>0,'tax_method'=>'1',
            'discount'=>0,'discount_Method'=>'2','product_id'=>$pB->id,'product_variant_id'=>null,
            'code'=>$pB->code,'name'=>$pB->name,'keep_stock'=>0,'imei_number'=>null,
        ]]],
    'settlement' => [ 'direction'=>$dir, 'amount'=>abs($net), 'method'=>'cash', 'account_id'=>null ],
];

// Invoke the orchestration exactly as store() does, but via the private legs through reflection so
// the test targets the business logic (the two authorize() lines are copied verbatim from the
// existing POS/return controllers and are exercised by the real HTTP endpoint, not here).
$req = new Request($payload);
$ctrl = app(App\Http\Controllers\ExchangeController::class);
$ref = new ReflectionClass($ctrl);
$mRet  = $ref->getMethod('createReturn');    $mRet->setAccessible(true);
$mSale = $ref->getMethod('createSale');       $mSale->setAccessible(true);
$mSet  = $ref->getMethod('settleExchange');   $mSet->setAccessible(true);

$grp = (string) Illuminate\Support\Str::uuid();
$rl  = array_values(array_filter($payload['return']['details'], fn($l)=>(float)$l['quantity']>0));
$sl  = $payload['sale']['details'];
$settleAmt = (float) $payload['settlement']['amount'];
$settleDir = $payload['settlement']['direction'];

$accBefore = (float) (App\Models\Account::orderBy('id')->value('balance') ?? 0);  // (no account used -> stays)
[$retId, $saleId, $money] = DB::transaction(function () use ($mRet,$mSale,$mSet,$ctrl,$req,$grp,$rl,$sl,$settleAmt,$settleDir) {
    \App\Support\Tenant::ensureBoundFromWarehouse($req->warehouse_id);
    $return = $mRet->invoke($ctrl, $req, $grp, $rl);
    $sale   = $mSale->invoke($ctrl, $req, $grp, $sl);
    $m = $mSet->invoke($ctrl, $req, $sale, $return, $settleDir, $settleAmt, 'cash', null);
    return [$return->id, $sale->id, $m];
}, 10);
$body = ['success'=>true,'return_id'=>$retId,'sale_id'=>$saleId,'exchange_group'=>$grp,'money'=>$money];
out("Orchestration OK -> " . json_encode($body));
check('orchestration produced both docs', $retId && $saleId, $fails);
$ret = SaleReturn::find($retId); $newSale = Sale::find($saleId);

// Invariants
$stockA1 = (float) product_warehouse::where('warehouse_id',$WH)->where('product_id',$pA->id)->whereNull('product_variant_id')->value('qte');
$stockB1 = (float) product_warehouse::where('warehouse_id',$WH)->where('product_id',$pB->id)->whereNull('product_variant_id')->value('qte');

check("returned product A stock +1 ({$stockA0} -> {$stockA1})", abs($stockA1-($stockA0+1))<1e-6, $fails);
check("sold product B stock -1 ({$stockB0} -> {$stockB1})", abs($stockB1-($stockB0-1))<1e-6, $fails);
check('both docs share the same exchange_group', $ret && $newSale && $ret->exchange_group===$grp && $newSale->exchange_group===$grp, $fails);
check('new sale GrandTotal == N', $newSale && abs($newSale->GrandTotal-$N)<0.01, $fails);
check('return GrandTotal == R', $ret && abs($ret->GrandTotal-$R)<0.01, $fails);

$salePaid = $newSale ? (float)$newSale->paid_amount : 0;
$retPaid  = $ret ? (float)$ret->paid_amount : 0;
$credit = min($R, $N);

// THE KEY FIX: the fully-settled bill must read as PAID, not "partial/due" — the return credit is
// applied to the new sale as a non-cash tender, so sale paid = credit + cash.
check('new sale is fully PAID', $newSale->payment_statut==='paid' && abs($salePaid-$N)<0.01, $fails);
check('return is fully settled (paid)', $ret->payment_statut==='paid' && abs($retPaid-$R)<0.01, $fails);
check('a "return credit" tender was applied to the sale', PaymentSale::where('sale_id',$saleId)->where('Reglement','return credit')->exists(), $fails);

$accAfter = (float) (App\Models\Account::orderBy('id')->value('balance') ?? 0);
if ($dir==='collect') {
    check('collect: cash collected == net', abs($money['cash_collect']-abs($net))<0.01, $fails);
    check('collect: no cash refund', $money['cash_refund']==0.0, $fails);
    check('collect: a cash PaymentSale == net exists', PaymentSale::where('sale_id',$saleId)->where('Reglement','cash')->where('montant',round(abs($net),2))->exists(), $fails);
} elseif ($dir==='refund') {
    check('refund: cash refund == |net| (capped by parent paid)', abs($money['cash_refund']-min(abs($net),$R-$N,(float)$parent->paid_amount))<0.01, $fails);
    check('refund: no cash collected', $money['cash_collect']==0.0, $fails);
    check('refund: a cash PaymentSaleReturns exists', PaymentSaleReturns::where('sale_return_id',$retId)->where('Reglement','cash')->exists(), $fails);
}
check('credit applied == min(R,N)', abs($money['credit_applied']-$credit)<0.01, $fails);

// Net ledger: both docs fully settled -> net customer position 0.
$saleDue = ($newSale->GrandTotal - $salePaid);
$retCredit = ($ret->GrandTotal - $retPaid);
check('net customer position settles to ~0', abs($saleDue - $retCredit) < 0.01, $fails);
out("  (credit applied {$money['credit_applied']} · cash collect {$money['cash_collect']} · cash refund {$money['cash_refund']})");

out("\nRESULT: " . ($fails===0 ? "ALL PASS ✅" : "{$fails} FAILURE(S) ❌"));
exit($fails===0 ? 0 : 1);
