<?php
declare(strict_types=1);

function physicalChecks(BuildChecks $c): void
{
    $b=$c->build;
    $case=$b['case'][0]['specs'] ?? [];
    $gpu=$b['gpu'][0]['specs'] ?? [];
    $cool=$b['cooler'][0]['specs'] ?? [];
    $board=$b['board'][0]['specs'] ?? [];
    $c->pair('case.board','Format motherboard',['board','form'],['case','forms'],'in','Pilih casing yang mendukung format motherboard.');
    $c->pair('gpu.length','Panjang GPU (mm)',['gpu','length'],['case','gpuClearance'],'max','Pilih GPU lebih pendek atau casing dengan ruang GPU lebih panjang.');
    $c->pair('gpu.slots','Ketebalan GPU (slot)',['gpu','thickness'],['case','expansionSlots'],'max','Periksa jumlah slot ekspansi casing.');
    $interface=$gpu['slotType'] ?? $gpu['pcie'] ?? '';
    $c->add('gpu.interface','Slot ekspansi GPU',['gpu'=>[isset($gpu['slotType'])?'slotType':'pcie'],'board'=>['x16Slots']],function()use($interface,$board){
        if (!preg_match('/x\s*16/i',$interface)) return ['unknown','Lebar slot fisik belum dapat dipastikan dari versi PCIe.'];
        return [$board['x16Slots']>=1?'passed':'conflict','Kartu memerlukan slot PCIe x16. Motherboard menyediakan '.$board['x16Slots'].' slot fisik x16.'];
    });
    $c->pair('cooler.socket','Socket dudukan cooler',['cpu','socket'],['cooler','sockets'],'in','Pilih cooler dengan kit pemasangan untuk socket processor.');
    $c->add('cooler.bracket','Ketersediaan kit pemasangan',['cooler'=>['bracket']],fn()=>['warning','Catatan dudukan: '.$cool['bracket'].'. Konfirmasikan kit fisik yang disertakan.']);
    $liquid=in_array($cool['cooling']??'', ['Cair','AIO'],true);
    if ($liquid) {
        $c->pair('cooler.radiator','Ukuran radiator (mm)',['cooler','radiator'],['case','radiators'],'in','Pilih casing atau radiator dengan ukuran yang sesuai.');
        $mounts=$case['radiatorMounts'][$cool['radiator']??'']??[];
        $c->add('cooler.position','Lokasi pemasangan radiator',['cooler'=>['radiator'],'case'=>['radiatorMounts']],fn()=>$mounts?['passed','Lokasi tercatat: '.implode(', ',$mounts).'.']:['unknown','Lokasi untuk ukuran radiator ini belum terverifikasi.']);
        if ($gpu) $c->add('gpu.radiator','Ruang GPU dengan radiator',['gpu'=>['length'],'cooler'=>['radiator'],'case'=>['gpuClearance']],fn()=>['warning','Posisi dan tebal radiator beserta kipas dapat mengurangi ruang GPU. Ukur ruang tersisa pada posisi yang digunakan.']);
    } elseif (!$cool || ($cool['cooling']??null)==='Udara') {
        $c->pair('cooler.height','Tinggi cooler udara (mm)',['cooler','height'],['case','coolerClearance'],'max','Pilih cooler lebih rendah atau casing dengan ruang tambahan.');
    } else {
        $c->add('cooler.type','Jenis pendingin',['cooler'=>['cooling']],fn()=>['unknown','Tentukan jenis pendingin untuk memeriksa dimensi.']);
    }
    $c->pair('psu.form','Format PSU',['psu','form'],['case','psuForms'],'in','Periksa format PSU dan dukungan casing.');
    storageChecks($c);
}

function storageChecks(BuildChecks $c): void
{
    $b=$c->build;$board=$b['board'][0]['specs']??[];$case=$b['case'][0]['specs']??[];
    $sata=$m2=$small=$large=0;$unknownForm=false;$protocolIssue=$sizeIssue=null;
    $unknownProtocol=$unknownSize=false;
    foreach ($b['storage'] as $row) {
        $d=$row['specs'];$q=$row['qty'];$form=$d['form']??'';$bus=$d['bus']??null;
        if (str_starts_with($form,'M.2')) {
            $m2+=$q;
            if (!in_array($bus,['SATA','NVMe'],true) || empty($board['m2Protocols'])) $unknownProtocol=true;
            elseif (!in_array($bus,$board['m2Protocols'],true)) {
                if (in_array('Lainnya',$board['m2Protocols'],true)) $unknownProtocol=true;
                else $protocolIssue=$row['name'].' membutuhkan M.2 '.$bus.'.';
            }
            $size=$d['m2Size']??substr($form,4);
            if (!$size || $size==='Lainnya' || empty($board['m2Sizes'])) $unknownSize=true;
            elseif (!in_array($size,$board['m2Sizes'])) $sizeIssue=$row['name'].' membutuhkan dudukan M.2 '.$size.'.';
        } elseif (in_array($form,['2,5 inci','3,5 inci'],true)) {
            if ($form==='2,5 inci') $small+=$q; else $large+=$q;
            if ($bus==='SATA') $sata+=$q; else $unknownProtocol=true;
        } else $unknownForm=true;
    }
    $disks=(bool)$b['storage'];
    if ($sata || $unknownForm || !$disks || $large || $small) {
        $ports=$board['sataPorts']??null;
        $c->add('storage.sata','Port SATA untuk drive kabel',['storage'=>['form','bus'],'board'=>['sataPorts']],function()use($ports,$sata,$m2,$board,$unknownForm,$unknownProtocol,$disks){
            $usable=$ports;$uncertain=false;
            if ($ports!==null && $m2 && $sata) {
                $disabled=$board['sharedSata']??null;
                if ($disabled===null) $uncertain=true;
                elseif ($m2>=($board['m2Slots']??PHP_INT_MAX)) $usable=max(0,$ports-$disabled);
                elseif ($sata>$ports-$disabled) $uncertain=true;
            }
            $status=$usable!==null && $sata>$usable?'conflict':(!$disks || $ports===null || $uncertain || $unknownForm || $unknownProtocol?'unknown':'passed');
            return [$status,"Drive SATA kabel: $sata. Port: ".($usable??'belum diketahui').'.'.($uncertain?' Alokasi M.2 dan port SATA bersama perlu diverifikasi.':'')];
        },'Periksa jumlah port dan tabel pembagian jalur motherboard.',true);
    }
    if ($m2 || $unknownForm || !$disks) {
        $max=$board['m2Slots']??null;
        $c->add('storage.m2','Alokasi slot M.2',['board'=>['m2Slots'],'storage'=>['form']],fn()=>[$max!==null && $m2>$max?'conflict':(!$disks || $max===null || $unknownForm?'unknown':'passed'),"$m2 drive M.2 untuk ".($max??'jumlah belum diketahui').' slot.'],'Sesuaikan jumlah drive M.2.',true);
        foreach (['protocol'=>[$protocolIssue,$unknownProtocol,'m2Protocols','Protokol'],'size'=>[$sizeIssue,$unknownSize,'m2Sizes','Ukuran']] as $id=>[$issue,$unknown,$key,$label]) {
            $c->add('storage.'.$id,$label.' M.2',['storage'=>['form','bus'],'board'=>[$key]],fn()=>[$issue?'conflict':(!$m2 || $unknown || $unknownForm || ($m2>1 && empty($board['uniformM2']))?'unknown':'passed'),$issue??'Pasangkan setiap drive ke slot dengan protokol dan ukuran fisik yang didukung.'],'Periksa spesifikasi tiap slot M.2.',true);
        }
    }
    if ($small || $large || $unknownForm) {
        $combo=$case['comboBays']??null;$dedicated=$case['dedicated25']??null;
        $c->add('storage.bays','Dudukan drive casing',['storage'=>['form'],'case'=>['comboBays','dedicated25']],function()use($small,$large,$combo,$dedicated,$case,$unknownForm){
            $n=$small+$large;$status='unknown';
            if (isset($case['bays']) && ctype_digit((string)$case['bays']) && $n>(int)$case['bays']) $status='conflict';
            elseif ($combo!==null && $dedicated!==null) $status=$large>$combo || $n>$combo+$dedicated?'conflict':($unknownForm?'unknown':'passed');
            return [$status,"Memerlukan $small dudukan 2,5 inci dan $large dudukan 3,5 inci. Verifikasi tipe serta jumlah bay."];
        },'Cocokkan tipe dudukan drive pada casing.',true);
    }
}