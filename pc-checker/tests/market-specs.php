<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404); exit;}
require __DIR__.'/../lib/market-data.php';
$cases=[
    ['ram','Kapasitas','16GB (2x8GB)',['capacity'=>16,'sticks'=>2]],
    ['ram','Tipe','DDR4 3200MHz',['ddr'=>'DDR4','speed'=>3200]],
    ['ram','Kapasitas','16GB',['capacity'=>16]],
    ['ram','Kapasitas','16GB (4x8GB)',['capacity'=>16]],
    ['cpu','Socket','AM4',['socket'=>'AM4']],
    ['cpu','TDP','65 W',['power'=>65,'powerBasis'=>'TDP']],
    ['cpu','Cores / Threads','6 Cores / 12 Threads',['cores'=>6,'threads'=>12]],
    ['gpu','Video Memory','6GB GDDR6 192-bit',['vram'=>6]],
    ['gpu','Min. PSU','450 W',['recommendedPsu'=>450]],
    ['gpu','Min. PSU','tidak diketahui',[]],
    ['cpu','TDP','hingga 65 W',[]]
];
foreach ($cases as [$category,$label,$nilai,$expected]) {
    $actual=checkerListingSpecs($category,[compact('label','nilai')]);
    if ($actual!==$expected) throw new RuntimeException($label);
}
echo count($cases)." kasus normalisasi lolos.\n";
