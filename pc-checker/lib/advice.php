<?php
declare(strict_types=1);

function gamingEvidence(array $build): array
{
    static $records;
    $records ??= json_decode(file_get_contents(__DIR__.'/../fixtures/performance.json'),true,32,JSON_THROW_ON_ERROR);
    $result=array_fill_keys(['1080p','1440p','4K'],null);
    $ids=[];
    foreach (['cpu','gpu'] as $key) {
        $row=$build[$key][0]??[];
        if (empty($row['referenceId']) || !empty($row['manual']['edited'])) return $result;
        $ids[$key]=$row['referenceId'];
    }
    foreach ($records as $record) {
        if ($record['cpu']===$ids['cpu'] && $record['gpu']===$ids['gpu']) $result[$record['resolution']]=$record;
    }
    return $result;
}

function replacementOptions(array $build,array $analysis,array $catalog): array
{
    $issues=array_filter($analysis['rules'],fn($r)=>$r['status']==='conflict' || (in_array($r['id'],['power.vendor','power.capacity'],true) && $r['status']==='warning'));
    $options=[];
    foreach ($build as $category=>$rows) {
        $related=array_filter($issues,fn($r)=>in_array($category,$r['categories'],true));
        if (!$related) continue;
        foreach ($rows as $index=>$row) {
            $found=0;
            foreach ($catalog['listings'] as $id=>$offer) {
                $model=listingModel($offer,$catalog['hardware']);
                if (($model['category']??'')!==$category || ($offer['stock']??0)<$row['qty'] || !isset($offer['price']) || $id===$row['id']) continue;
                $trial=$build;
                $trial[$category][$index]=['source'=>'cart','id'=>$id,'qty'=>$row['qty']];
                try {$candidate=evaluateBuild($trial,$catalog)['build'];} catch (InvalidArgumentException $e) {continue;}
                $new=array_column(analyzeHardware($candidate)['rules'],'status','id');
                $old=array_column($analysis['rules'],'status','id');
                $introduced=array_filter($new,fn($status,$key)=>$status==='conflict' && ($old[$key]??null)!=='conflict',ARRAY_FILTER_USE_BOTH);
                if ($introduced) continue;
                $passed=array_filter($related,fn($r)=>($new[$r['id']]??null)==='passed');
                if (!$passed) continue;
                $options[]=['category'=>$category,'index'=>$index,'id'=>$id,'checks'=>array_values(array_column($passed,'title')),'owned'=>$row['source']==='owned'];
                if (++$found===2) break;
            }
        }
    }
    usort($options,fn($a,$b)=>$a['owned']<=>$b['owned']);
    return $options;
}