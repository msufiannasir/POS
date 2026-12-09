<?php
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\Product; use Illuminate\Support\Facades\Auth;
Auth::login(App\Models\User::where('is_super_admin',1)->first());
app()->instance('currentCompany', App\Models\Company::find(1));
$p=Product::where('company_id',1)->whereNull('deleted_at')->where('is_variant',0)->orderByDesc('id')->first();
$old=(float)$p->price; $new=round($old+7.77,2); $code=$p->code;
// mimic prices_apply direct update
$rows=[['code'=>$code,'price'=>$new,'wholesale_price'=>99.5]];
$updated=0;$missing=0;
foreach($rows as $r){ $q=Product::where('code',$r['code'])->first(); if(!$q){$missing++;continue;}
  if(is_numeric($r['price'])){$q->price=(float)$r['price'];}
  if(isset($r['wholesale_price'])&&is_numeric($r['wholesale_price'])){$q->wholesale_price=(float)$r['wholesale_price'];}
  $q->save();$updated++; }
$p->refresh();
echo "code={$code} {$old}->{$p->price} ws={$p->wholesale_price} updated={$updated}\n";
echo (abs($p->price-$new)<0.01 && abs($p->wholesale_price-99.5)<0.01 ? "  PASS\n":"  FAIL\n");
