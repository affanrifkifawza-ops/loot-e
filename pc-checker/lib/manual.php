<?php
declare(strict_types=1);

function manualFields(): array
{
    static $schema;
    return $schema ??= json_decode(file_get_contents(__DIR__.'/../fixtures/manual-fields.json'), true, 32, JSON_THROW_ON_ERROR);
}

function referenceInputs(array $m): array
{
    if ($m['category'] === 'ram' && !empty($m['sticks']) && isset($m['capacity'])) $m['moduleGB'] = $m['capacity'] / $m['sticks'];
    if ($m['category'] === 'storage') {
        $m['size'] = $m['capacity'] ?? null;
        $m['unit'] = isset($m['capacity']) ? 'GB' : null;
        if (str_starts_with($m['form'] ?? '', 'M.2 ')) {
            $m['m2Size'] = substr($m['form'],4);
            $m['form'] = 'M.2';
        }
    }
    if (($m['cooling'] ?? '') === 'AIO') $m['cooling'] = 'Cair';
    if (preg_match('/^(\d+) W$/', $m['gpuPower'] ?? '', $match)) $m['gpuWatts'] = (int)$match[1];
    if (($m['connector'] ?? '') === '1 × 8-pin') $m['gpuPlug1'] = 1;
    $out = ['name'=>$m['name']];
    foreach (manualFields()[$m['category']] as $f) {
        $v = $m[$f['key']] ?? null;
        if ($f['type'] === 'multi') $v = array_values(array_intersect($v ?? [], $f['options'])) ?: null;
        if ($f['type'] === 'select' && !in_array($v,$f['options'],true)) $v = null;
        $out[$f['key']] = $v;
    }
    return $out;
}

function manualValue(array $f, mixed $v): mixed
{
    if ($v === null || $v === '' || $v === []) return null;
    $type = $f['type'];
    if ($type === 'int' || $type === 'number') {
        if (is_numeric($v) && is_finite((float)$v) && $v >= 0 && $v <= 1000000 && ($type !== 'int' || (float)$v === floor((float)$v))) {
            return $type === 'int' ? (int)$v : (float)$v;
        }
    } elseif ($type === 'multi') {
        if (is_array($v) && array_is_list($v) && count($v)<=count($f['options'])) {
            foreach ($v as $item) if (!in_array($item,$f['options'],true)) throw new InvalidArgumentException('Pilihan tidak valid.');
            return array_values(array_unique($v));
        }
    } elseif ($type === 'select') {
        if (in_array($v,$f['options'],true)) return $v;
    } elseif (is_string($v) && strlen($v)<=240) {
        return trim($v) === '' ? null : trim($v);
    }
    throw new InvalidArgumentException('Periksa isian '.$f['label'].'.');
}

function ownedModel(array $input, string $category, array $hardware): array
{
    $ref = $input['referenceId'] ?? null;
    if ($ref !== null && (!is_string($ref) || ($hardware[$ref]['category'] ?? null) !== $category)) throw new InvalidArgumentException('Referensi tidak sesuai.');
    $defaults = $ref === null ? [] : referenceInputs($hardware[$ref]);
    $raw = $input['values'] ?? null;
    $edited = $input['edited'] ?? [];
    if (!is_array($raw) || !is_array($edited)) throw new InvalidArgumentException('Spesifikasi tidak valid.');
    $values = $origin = [];
    foreach (array_merge([['key'=>'name','label'=>'Nama komponen','type'=>'text']],manualFields()[$category]) as $f) {
        $k = $f['key'];
        $condition = $f['when'] ?? null;
        $v = $condition && ($values[$condition[0]] ?? null) !== $condition[1] ? null : manualValue($f,$raw[$k] ?? null);
        $values[$k] = $v;
        $origin[$k] = $v === null ? 'unknown' : (isset($defaults[$k]) && $defaults[$k] == $v && !in_array($k,$edited,true) ? 'reference' : 'user');
    }
    if ($values['name'] === null) throw new InvalidArgumentException('Isi nama atau model hardware.');
    $model = ['category'=>$category] + $values;
    if ($category === 'ram') $model['capacity'] = isset($values['moduleGB'],$values['sticks']) ? $values['moduleGB']*$values['sticks'] : null;
    if ($category === 'storage') {
        $model['capacity'] = isset($values['size'],$values['unit']) ? $values['size']*($values['unit']==='TB'?1000:1) : null;
        if ($model['form']==='M.2' && $values['m2Size']) $model['form'] .= ' '.$values['m2Size'];
    }
    if ($category === 'gpu' && isset($values['gpuWatts'])) $model['gpuPower']=$values['gpuWatts'].' W';
    // Carry technical details outside the editable schema only for the identified reference.
    if ($ref !== null && $origin['name']==='reference') {
        $extra=array_diff_key($hardware[$ref],$defaults,$model);
        if (in_array('user',array_diff_key($origin,['bios'=>true]),true)) $extra=[];
        foreach ($extra as $key=>$value) {
            $model[$key]=$value;
            $origin[$key]='reference';
        }
    }
    return [$model,['referenceId'=>$ref,'values'=>$values,'edited'=>array_keys($origin,'user',true),'provenance'=>$origin]];
}