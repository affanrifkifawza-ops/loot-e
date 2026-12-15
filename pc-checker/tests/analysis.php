<?php
declare(strict_types=1);
require __DIR__.'/../lib/checker.php';
require __DIR__.'/../lib/analysis.php';
require __DIR__.'/../lib/advice.php';
set_error_handler(function($severity,$message){throw new ErrorException($message,0,$severity);});
require __DIR__.'/fixture-data.php';
$data=testCheckerCatalog();
$data['listings']=json_decode(file_get_contents(__DIR__.'/../fixtures/listings.json'),true,512,JSON_THROW_ON_ERROR);
$data['cart']+=array_fill_keys(array_keys($data['listings']),99);
function catRow($id,$n=1,$source='cart'): array {return ['id'=>$id,'source'=>$source,'qty'=>$n];}
function ownedRow($category,$values,$n=1): array {return catRow('manual-'.$category,$n,'owned')+['manual'=>['values'=>['name'=>'Test '.$category]+$values]];}
function runBuild($input): array {global $data;return evaluateBuild($input,$data)['build'];}
function stateOf($input,$rule): string {return array_column(analyzeHardware(runBuild($input))['rules'],'status','id')[$rule];}
function same($actual,$expected,$label): void {
    if ($actual!==$expected) throw new RuntimeException("$label: ".json_encode($actual).' vs '.json_encode($expected));
    echo "OK $label\n";
}
$input=['cpu'=>[catRow('offer-r3600')],'board'=>[catRow('offer-h61')]];
same(stateOf($input,'cpu.socket'),'conflict','A. AM4 + LGA1155');
$input['board']=[catRow('offer-b550')];
same(stateOf($input,'cpu.socket'),'passed','B. socket cocok');
same(stateOf($input,'cpu.support'),'passed','B. CPU pada QVL');
same(stateOf($input,'cpu.bios'),'unknown','B. BIOS terpasang tidak diketahui');
$input['ram']=[catRow('ram-104')];
same(stateOf($input,'ram.ddr'),'conflict','C. DDR5 vs DDR4');
$input['board']=[catRow('offer-h61')];$input['ram']=[catRow('ram-103',2)];
same(stateOf($input,'ram.slots'),'conflict','D. empat modul untuk dua slot');
same(stateOf($input,'ram.capacity'),'conflict','E. 32 GB vs 16 GB');
$input=['board'=>[catRow('offer-b550')],'case'=>[ownedRow('case',['forms'=>['Micro-ATX'],'gpuClearance'=>200,'coolerClearance'=>150])],
        'gpu'=>[catRow('offer-rx580')],'cooler'=>[catRow('offer-redux')]];
same(stateOf($input,'case.board'),'conflict','F. format ATX');
same(stateOf($input,'gpu.length'),'conflict','G. panjang kartu');
same(stateOf($input,'cooler.height'),'conflict','H. tinggi cooler');
$disk=['board'=>[catRow('offer-b550')],'storage'=>[ownedRow('drive',['form'=>'M.2','m2Size'=>'2230','bus'=>'NVMe'],3)]];
same(stateOf($disk,'storage.m2'),'conflict','I. agregat tiga M.2');
same(stateOf($disk,'storage.size'),'conflict','I. ukuran M.2');
$disk['board']=[ownedRow('board',['m2Protocols'=>['SATA'],'m2Slots'=>2])];
same(stateOf($disk,'storage.protocol'),'conflict','I. protokol M.2');
$disk=['board'=>[catRow('offer-b550')],'storage'=>[ownedRow('sata',['form'=>'2,5 inci','bus'=>'SATA'],5),catRow('offer-nv3',2)]];
same(stateOf($disk,'storage.sata'),'conflict','I. port SATA nonaktif karena pembagian jalur');
$power=['gpu'=>[catRow('offer-rx580')],'psu'=>[catRow('offer-cx430')]];
same(stateOf($power,'power.vendor'),'warning','J. rekomendasi PSU produsen');
same(stateOf($power,'power.capacity'),'unknown','J. daya sistem parsial');
$power['psu']=[ownedRow('psu',['watts'=>600,'plug3'=>0])];
same(stateOf($power,'power.gpu'),'conflict','J. PCIe 8-pin kurang');
$power['psu']=[catRow('offer-cx550')];
same(stateOf($power,'power.gpu'),'passed','J. alokasi konektor GPU');
$full=runBuild(['cpu'=>[catRow('offer-r3600')],'gpu'=>[catRow('offer-rx580')],'board'=>[catRow('offer-b550')],'ram'=>[catRow('ram-101')],'storage'=>[catRow('offer-a400')],'cooler'=>[catRow('offer-redux')],'psu'=>[catRow('offer-cx550')]]);
// Synthetic electrical values exercise thresholds only; no production fixture uses them.
$full['cpu'][0]['specs']['powerBasis']='Batas daya maksimum';
foreach (['board','ram','cooler','storage'] as $k) $full[$k][0]['specs']['loadWatts']=25;
$analysis=analyzeHardware($full);
same($analysis['power']['subtotal'],350,'J. beban lengkap sintetis PSU dikecualikan');
same(array_column($analysis['rules'],'status','id')['power.capacity'],'passed','J. 350 W vs 550 W');
$full['psu'][0]['specs']['watts']=300;
same(array_column(analyzeHardware($full)['rules'],'status','id')['power.capacity'],'warning','J. beban melebihi kapasitas');
same(gamingEvidence($full)['1440p']['classification'],'Potensi GPU Bottleneck','K. konteks World War Z');
same(gamingEvidence($full)['4K'],null,'K. 4K tanpa bukti');
$mix=['cpu'=>[ownedRow('cpu',['socket'=>'AM4'])],'board'=>[catRow('offer-h61')],'ram'=>[catRow('ram-101',1,'cart')]];
$analysis=analyzeHardware(runBuild($mix));
same($analysis['rules'][0]['status'],'conflict','L/M. CPU sendiri dan motherboard katalog');
same($analysis['rules'][0]['values'][0]['provenance'],'user','L. sumber spesifikasi');
same($analysis['power']['subtotal'],null,'L. subtotal kosong');
same(stateOf($mix,'ram.ddr'),'conflict','M. RAM keranjang');
$mix['cpu']=[ownedRow('cpu',[])];
same(stateOf($mix,'cpu.socket'),'unknown','N. hanya nama');
same(gamingEvidence(runBuild($mix))['1080p'],null,'N. model tak dikenal');
$mix['cpu']=[catRow('offer-i33220')];
same(stateOf($mix,'cpu.socket'),'passed','O. penggantian menyelesaikan konflik');
$bios=['cpu'=>[catRow('offer-r3600')],'board'=>[catRow('manual-bios',1,'owned')+['manual'=>['referenceId'=>'b550','values'=>referenceInputs($data['hardware']['b550'])]]]];
$bios['board'][0]['manual']['values']['bios']='0300';
same(stateOf($bios,'cpu.bios'),'warning','B. BIOS di bawah minimum QVL');
$bios['board'][0]['manual']['values']['bios']='0320';
same(stateOf($bios,'cpu.bios'),'passed','B. versi minimum sama');
$cool=['case'=>[catRow('offer-4000d')],'cpu'=>[catRow('offer-i33220')],'cooler'=>[catRow('offer-lf240')]];
same(stateOf($cool,'cooler.socket'),'conflict','H. socket cooler AIO');
same(stateOf($cool,'cooler.radiator'),'passed','H. radiator 240 mm');
same(stateOf($cool,'cooler.position'),'passed','H. posisi radiator terdokumentasi');
$unknown=['gpu'=>[ownedRow('gpu',['gpuWatts'=>0])]];
same(analyzeHardware(runBuild($unknown))['power']['subtotal'],null,'N. nilai GPU nol tidak menjadi daya sistem');
$connect=['gpu'=>[ownedRow('gpu',['gpuPlug0'=>1,'gpuPlug1'=>1,'gpuPlug2'=>0,'gpuPlug3'=>0])],'psu'=>[ownedRow('psu',['plug2'=>0,'plug3'=>1])]];
same(stateOf($connect,'power.gpu'),'conflict','J. satu konektor 6+2 tidak dihitung dua kali');
$drive=['storage'=>[catRow('offer-a400',2)],'psu'=>[ownedRow('psu',['plug6'=>1])]];
same(stateOf($drive,'power.sata'),'conflict','I/J. dua SSD SATA memerlukan dua konektor daya');
