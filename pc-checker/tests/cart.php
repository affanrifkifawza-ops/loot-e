<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require __DIR__.'/../lib/checker.php';
require __DIR__.'/../lib/cart.php';
require __DIR__.'/fixture-data.php';
$data=testCheckerCatalog();
function test(bool $ok,string $name):void {if (!$ok)throw new RuntimeException($name);echo "OK $name\n";}
function memoryRow(string $id,int $qty,string $source='cart'):array {return compact('source','id','qty');}
foreach ([['ram-101',3,'cart'],['ram-101',1,'catalog'],['ram-102',1,'cart']] as [$id,$qty,$source]){
    try{evaluateBuild(['ram'=>[memoryRow($id,$qty,$source)+['cartItemId'=>'demo/'.$id]]],$data);}
    catch(InvalidArgumentException){test(true,'Sumber dan jumlah divalidasi');continue;}
    throw new RuntimeException('Pilihan di luar keranjang diterima');
}
foreach ([['ram',['name'=>'']],['psu',['name'=>'Contoh','watts'=>-1]],['board',['name'=>'Board','slots'=>1.5]],['ram',['name'=>'RAM','ddr'=>[],'moduleGB'=>'x']]] as [$k,$v]){
    try {ownedModel(['values'=>$v],$k,$data['hardware']);throw new RuntimeException('input');}catch(InvalidArgumentException){test(true,'Validasi manual '.$k);}
}
$data['cart']['tanpa-ref']=1;
$data['listings']['tanpa-ref']=['category'=>'cpu','model'=>null,'name'=>'CPU dari penjual','specs'=>['socket'=>'AM4'],'price'=>123,'stock'=>2];
$r=evaluateBuild(['cpu'=>[memoryRow('tanpa-ref',1)]],$data);
test($r['build']['cpu'][0]['referenceId']===null && $r['build']['cpu'][0]['specificationSource']==='listing' && $r['total']===123,'Listing tanpa referensi hardware');
