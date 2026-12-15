<?php
declare(strict_types=1);

function powerChecks(BuildChecks $c): array
{
    $b=$c->build;$items=$missing=[];$total=0;$estimated=false;
    foreach (['cpu'=>'power','gpu'=>'gpuWatts','board'=>'loadWatts','ram'=>'loadWatts','cooler'=>'loadWatts','storage'=>'loadWatts'] as $category=>$field) {
        if (!$b[$category]) $missing[]=CHECKER_CATEGORIES[$category].' belum dipilih';
        foreach ($b[$category] as $row) {
            $fact=analysisFact($row,$field);$s=$row['specs'];
            if ($fact['value']===null) {$missing[]=$row['name'];continue;}
            $basis=$s['powerBasis']??($category==='gpu'?'Daya kartu':'Daya komponen');
            $watts=$fact['value']*$row['qty'];
            $total+=$watts;
            if ($category==='cpu' && $basis!=='Batas daya maksimum') $estimated=true;
            $items[]=$fact+['watts'=>$watts,'basis'=>$basis];
        }
    }
    $rated=isset($b['psu'][0])?analysisFact($b['psu'][0],'watts')['value']:null;
    $c->add('power.capacity','Kapasitas dan cadangan PSU',['psu'=>['watts'],'cpu'=>['power'],'gpu'=>['gpuWatts'],'board'=>['loadWatts'],'ram'=>['loadWatts'],'cooler'=>['loadWatts'],'storage'=>['loadWatts']],function()use($rated,$total,$items,$missing,$estimated){
        if (!$items || !$rated) return ['unknown','Data konsumsi atau kapasitas PSU belum tersedia.'];
        if ($total>$rated) return ['warning',"Subtotal $total W sudah melebihi rating PSU $rated W."];
        if ($missing || $estimated) return ['unknown','Cadangan daya sistem belum dapat dipastikan dari subtotal atau TDP.'];
        $margin=$rated-$total;
        return [$margin<$rated*0.2?'warning':'passed',"Cadangan estimasi $margin W. Ambang perencanaan demo: 20% kapasitas PSU."];
    },'Bandingkan beban lengkap, rating PSU, serta rekomendasi produsen.',true);
    $gpu=$b['gpu'][0]['specs']??[];$psu=$b['psu'][0]['specs']??[];
    $c->add('power.vendor','Rekomendasi PSU produsen GPU',['gpu'=>['recommendedPsu'],'psu'=>['watts']],fn()=>[$rated<$gpu['recommendedPsu']?'warning':'passed','Produsen GPU merekomendasikan '.$gpu['recommendedPsu'].' W. Rating PSU '.$rated.' W.']);
    foreach (['atx'=>['atxRequired','plug0','ATX 24-pin'],'eps'=>['epsRequired','plug1','EPS CPU']] as $id=>[$need,$stock,$label]) {
        $c->pair('power.'.$id,'Konektor '.$label,['board',$need],['psu',$stock],'max','Periksa kabel native PSU dan konektor motherboard.');
    }
    $c->add('power.gpu','Konektor daya GPU',['gpu'=>['gpuPlug0','gpuPlug1','gpuPlug2','gpuPlug3'],'psu'=>['plug2','plug3','plug4','plug5']],function()use($gpu,$psu,$b){
        $need6=$gpu['gpuPlug0']??null;$need8=$gpu['gpuPlug1']??null;
        $flex=$psu['plug3']??null;$fixed=$psu['plug2']??null;
        $unknown=!$b['gpu'] || !$b['psu'] || $need8===null || $need6===null;
        if ($need8>0 && $flex===null) $unknown=true;
        if ($flex!==null && $need8>$flex) return ['conflict',"GPU perlu $need8 konektor PCIe 8-pin. PSU menyediakan $flex konektor 6+2."];
        if ($need6>0 && ($fixed??0)+max(0,($flex??0)-($need8??0))<$need6) {
            if ($fixed!==null && $flex!==null) return ['conflict','Konektor PCIe 6-pin dan sisa 6+2 tidak cukup.'];
            $unknown=true;
        }
        foreach ([2=>4,3=>5] as $g=>$p) {
            $need=$gpu['gpuPlug'.$g]??null;$have=$psu['plug'.$p]??null;
            if ($need===null || ($need>0 && $have===null)) $unknown=true;
            elseif ($need>0 && $need>$have) {
                $other=$psu['plug'.($p===4?5:4)]??null;
                if ($other===0) return ['conflict','Konektor native 16-pin yang diperlukan tidak tersedia.'];
                $unknown=true;
            }
        }
        return [$unknown?'unknown':'passed','Alokasi konektor PCIe native memperhitungkan 6+2 yang sudah dipakai. Verifikasi kabel dan rating untuk konektor 16-pin.'];
    },'Periksa tipe dan jumlah konektor PCIe pada PSU.',true);
    $drives=0;$uncertain=false;
    foreach ($b['storage'] as $r) {
        $f=$r['specs']['form']??'';$bus=$r['specs']['bus']??'';
        if ($bus==='SATA' && in_array($f,['2,5 inci','3,5 inci'],true)) $drives+=$r['qty'];
        elseif (!str_starts_with($f,'M.2')) $uncertain=true;
    }
    if ($drives || $uncertain) {
        $available=$psu['plug6']??null;
        $c->add('power.sata','Konektor daya SATA',['storage'=>['form','bus'],'psu'=>['plug6']],fn()=>[$available!==null && $drives>$available?'conflict':($available===null || $uncertain?'unknown':'passed'),"Drive memerlukan $drives konektor daya SATA yang diketahui. PSU: ".($available??'belum diketahui').'.'],'Periksa kabel daya SATA.',true);
    }
    return ['subtotal'=>$items?$total:null,'rated'=>$rated,'items'=>$items,'missing'=>$missing,'estimated'=>$estimated,'complete'=>$items && !$missing && !$estimated];
}