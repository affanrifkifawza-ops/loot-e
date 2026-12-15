<?php
declare(strict_types=1);

// Facts are taken only from evaluateBuild()'s server-normalized rows.
function analysisFact(array $row,string $key): array
{
    $v=$row['specs'][$key] ?? null;
    if (in_array($key,['gpuWatts','power','watts','length','height','thickness','gpuClearance','coolerClearance'],true) && is_numeric($v) && $v<=0) $v=null;
    if ($v === '' || $v === [] || $v === 'Lainnya') $v=null;
    $origin=$row['manual']['provenance'][$key] ?? ($row['specificationSource'] ?? 'reference');
    if ($origin==='manual' && $key==='capacity' && $row['category']==='ram') {
        $origin=in_array('user',array_intersect_key($row['manual']['provenance'],array_flip(['moduleGB','sticks'])),true)?'user':'reference';
    }
    return ['entryId'=>$row['entryId'],'name'=>$row['name'],'field'=>$key,'value'=>$v,
        'quantity'=>$row['qty'],'provenance'=>$v===null?'unknown':$origin];
}

function specKey(mixed $v): string
{
    $key=strtolower(preg_replace('/[\s_-]+/','',(string)$v));
    return ['matx'=>'microatx','uatx'=>'microatx','mitx'=>'miniitx'][$key] ?? $key;
}

final class BuildChecks
{
    public array $rules=[];
    public function __construct(public array $build) {}
    public function add(string $id,string $title,array $fields,callable $decide,string $action='Lengkapi spesifikasi yang dibandingkan.',bool $partial=false): void
    {
        $facts=$missing=$ids=[];
        foreach ($fields as $category=>$keys) {
            if (empty($this->build[$category])) $missing[]=CHECKER_CATEGORIES[$category];
            foreach ($this->build[$category] ?? [] as $row) {
                $ids[]=$row['entryId'];
                foreach ($keys as $key) {
                    $fact=analysisFact($row,$key);
                    $facts[]=$fact;
                    if ($fact['value']===null) $missing[]=$row['name'].' · '.$key;
                }
            }
        }
        [$status,$detail]=(!$missing || $partial) ? $decide() : ['unknown','Data untuk pemeriksaan ini belum lengkap.'];
        $this->rules[]=['id'=>$id,'title'=>$title,'categories'=>array_keys($fields),'entryIds'=>array_values(array_unique($ids)),
            'status'=>$status,'detail'=>$detail,'values'=>$facts,'missing'=>$missing,'action'=>$action];
    }
    public function pair(string $id,string $title,array $a,array $b,string $op,string $action): void
    {
        [$left,$k]=$a;[$right,$v]=$b;
        $this->add($id,$title,[$left=>[$k],$right=>[$v]],function()use($left,$right,$k,$v,$op,$id){
            $x=$this->build[$left][0]['specs'][$k];$y=$this->build[$right][0]['specs'][$v];
            $ok=match($op){'eq'=>specKey($x)===specKey($y),'max'=>$x<=$y,'in'=>in_array(specKey($x),array_map('specKey',$y),true)};
            $display=is_array($y)?implode(', ',$y):$y;
            if ($id==='gpu.length' && !$ok) return ['conflict',"Panjang GPU $x mm melampaui ruang casing $y mm sebesar ".($x-$y).' mm.'];
            if ($id==='cooler.height' && !$ok) return ['conflict',"Tinggi cooler $x mm melampaui batas casing $y mm."];
            if ($id==='cpu.socket' && !$ok) return ['conflict',"Processor dan motherboard tidak kompatibel. Processor menggunakan socket $x, sedangkan motherboard menggunakan socket $y."];
            if ($op==='in' && !$ok && (in_array('Lainnya',$y,true) || (specKey($x)==='eatx' && str_contains(strtolower($display),'e-atx')))) return ['unknown','Daftar dukungan memerlukan ukuran atau tipe yang lebih rinci.'];
            return [$ok?'passed':'conflict',CHECKER_CATEGORIES[$left]." · $x dibandingkan dengan ".CHECKER_CATEGORIES[$right]." · $display."];
        },$action);
    }
}

function coreChecks(BuildChecks $c): void
{
    $b=$c->build;
    $c->pair('cpu.socket','Socket processor',['cpu','socket'],['board','socket'],'eq','Ganti Processor atau Motherboard dengan socket yang sama.');
    $cpu=$b['cpu'][0]??[];$board=$b['board'][0]['specs']??[];
    $ref=$cpu['referenceId']??'';
    if (isset($cpu['manual']) && in_array('user',$cpu['manual']['provenance'],true)) $ref='';
    $min=$board['cpuSupport'][$ref]??null;
    $c->add('cpu.support','Dukungan model CPU',['cpu'=>['name'],'board'=>['cpuSupport']],fn()=>$min===null?['unknown','Model belum diverifikasi pada daftar dukungan produsen.']:['passed','Model tercantum pada daftar dukungan motherboard.']);
    $c->add('cpu.bios','Versi BIOS',['cpu'=>['name'],'board'=>['cpuSupport','bios']],function()use($min,$board){
        if ($min===null || !ctype_digit((string)$board['bios']) || !ctype_digit((string)$min)) return ['unknown','Versi minimum untuk model ini belum dapat dibandingkan.'];
        return [(int)$board['bios']>=(int)$min?'passed':'warning','BIOS terpasang '.$board['bios'].', minimum '.$min.'.'];
    });
    foreach (['ddr'=>'Generasi DDR','form'=>'Bentuk modul RAM','ecc'=>'Dukungan ECC'] as $key=>$title) {
        $bk=['ddr'=>'ddr','form'=>'memoryForms','ecc'=>'eccModes'][$key];
        $c->add('ram.'.$key,$title,['ram'=>[$key],'board'=>[$bk]],function()use($b,$key,$board,$bk){
            $allowed=array_map('specKey',(array)($board[$bk]??[]));$unknown=!$allowed || !$b['ram'];$values=[];
            foreach ($b['ram'] as $r) {
                $value=analysisFact($r,$key)['value'];
                if ($value===null){$unknown=true;continue;}
                if ($key==='ecc' && specKey($value)==='ecc' && !empty($board['conditionalEcc'])) {$unknown=true;continue;}
                $values[]=specKey($value);
                if (($key==='ddr' && count(array_unique($values))>1) || ($allowed && !in_array('lainnya',$allowed,true) && !in_array(specKey($value),$allowed,true))) return ['conflict',$r['name']." menggunakan $value. Acuan motherboard: ".implode(', ',(array)($board[$bk]??[])).'. Periksa semua modul yang dipilih.'];
            }
            return [$unknown || in_array('lainnya',$allowed,true)?'unknown':'passed','Pemeriksaan berdasarkan jenis modul dan dukungan yang tercatat.'];
        },'Pilih RAM sesuai spesifikasi motherboard.',true);
    }
    foreach (['slots'=>['sticks','slot DIMM'],'capacity'=>['capacity','GB RAM']] as $k=>[$rk,$unit]){
        $c->add('ram.'.$k,'Kebutuhan '.$unit,['ram'=>[$rk],'board'=>[$k]],function()use($b,$board,$k,$rk,$unit){
            $n=0;$complete=(bool)$b['ram'];
            foreach ($b['ram'] as $r) {
                if (!isset($r['specs'][$rk])) $complete=false;
                else $n+=$r['qty']*$r['specs'][$rk];
            }
            $max=$board[$k]??null;
            $status=$max!==null && $n>$max?'conflict':($complete && $max!==null?'passed':'unknown');
            return [$status,($complete?'Total':'Subtotal diketahui')." $n $unit. Batas motherboard: ".($max===null?'belum diketahui':"$max $unit").'.'];
        },'Periksa jumlah kit atau pilih motherboard dengan batas yang cukup.',true);
    }
}

require_once __DIR__.'/physical.php';
require_once __DIR__.'/power.php';

function analyzeHardware(array $build): array
{
    $checks=new BuildChecks($build);
    coreChecks($checks);
    physicalChecks($checks);
    $power=powerChecks($checks);
    $counts=array_replace(array_fill_keys(['conflict','warning','unknown','passed'],0),array_count_values(array_column($checks->rules,'status')));
    $status=$counts['conflict']?'conflict':($counts['warning']?'warning':($counts['unknown']?'unknown':'passed'));
    return ['power'=>$power,'rules'=>$checks->rules,'counts'=>$counts,'status'=>$status];
}