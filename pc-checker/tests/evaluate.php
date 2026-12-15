<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/checker.php';

require __DIR__.'/fixture-data.php';
$data = testCheckerCatalog();
$data['listings']=json_decode(file_get_contents(__DIR__.'/../fixtures/listings.json'),true,512,JSON_THROW_ON_ERROR);
$data['cart']+=array_fill_keys(array_keys($data['listings']),99);
function verify(bool $condition, string $case): void {
    if (!$condition) throw new RuntimeException($case);
    echo "OK $case\n";
}
function row(string $id, int $qty=1, string $source='cart'): array {
    return compact('source','id','qty');
}
$old = ['board'=>'board-d4', 'ram'=>[row('ram-101',2)]];
$r = evaluateBuild($old, $data);
verify($r['status']==='match' && $r['total']===500000 && $r['categories']===2 && $r['sticks']===2, 'Rakitan Phase 1');
verify(evaluateBuild([], $data)['categories']===0, 'Casing ilustratif tidak terhitung');
$full = ['cpu'=>[row('offer-r3600')], 'board'=>[row('offer-b550')], 'gpu'=>[row('offer-750ti')],
    'ram'=>[row('ram-103',2)], 'cooler'=>[row('offer-redux')], 'psu'=>[row('offer-cx550')],
    'storage'=>[row('offer-a400',2),row('offer-nv3')], 'case'=>[row('offer-4000d')]];
$r = evaluateBuild($full, $data);
verify($r['categories']===8 && $r['total']===8940000 && $r['sticks']===4 && $r['capacity']===32 &&
    $r['driveCount']===3 && $r['driveCapacity']===1480, 'Delapan kategori / dua kit / tiga drive');
$full['storage'][] = row('offer-barracuda');
$r = evaluateBuild($full, $data);
verify($r['total']===8940000 && $r['unpriced']===1, 'Harga tidak diketahui');
$full['board']=[row('offer-h61')];
$r=evaluateBuild($full,$data);
verify($r['status']==='conflict' && count($r['issues'])===3 && $r['categories']===8, 'DDR, kapasitas, slot dan pilihan tetap ada');
verify(evaluateBuild(['board'=>'board-unknown','ram'=>[row('unknown-ram',1,'owned')]],$data)['status']==='unknown', 'Spesifikasi kosong');
verify(evaluateBuild(['ram'=>[row('beast8',1,'owned')]],$data)['total']===0, 'RAM sendiri gratis');
$data['hardware']['board-d4']['slots']=null;
verify(evaluateBuild($old,$data)['status']==='unknown', 'Profil motherboard parsial');
foreach ([
    ['cpu'=>[row('offer-r3600',2)]], ['cpu'=>[row('offer-r3600'),row('offer-r7600')]],
    ['gpu'=>[row('offer-r3600')]], ['ram'=>[row('ram-101',3),row('ram-101',2,'cart')]],
    ['ram'=>[row('ram-101',3,'cart')]], ['storage'=>[row('offer-a400',0)]],
    ['board'=>[row('b550',1,'owned')]], ['case'=>[row('offer-3000d',1,'catalog')]]
] as $i=>$bad) {
    try { evaluateBuild($bad,$data); } catch (InvalidArgumentException) { verify(true,"Validasi entri $i"); continue; }
    throw new RuntimeException("Entri tidak valid diterima $i");
}