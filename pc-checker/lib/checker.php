<?php
declare(strict_types=1);

require_once __DIR__.'/manual.php';

const CHECKER_CATEGORIES = [
    'cpu'=>'Processor', 'board'=>'Motherboard', 'gpu'=>'Graphics Card', 'ram'=>'RAM',
    'cooler'=>'CPU Cooler', 'psu'=>'Power Supply', 'storage'=>'Storage', 'case'=>'Casing',
];

require_once __DIR__.'/market-data.php';

function listingModel(?array $listing, array $hardware): ?array
{
    if (!$listing) return null;
    $ref = $listing['model'] ?? null;
    if ($ref !== null) return $hardware[$ref] ?? null;
    if (!isset(CHECKER_CATEGORIES[$listing['category'] ?? '']) || empty($listing['name'])) return null;
    return ['category'=>$listing['category'],'name'=>$listing['name']] + ($listing['specs'] ?? []);
}

function normalizeBuild(array $input): array
{
    if (array_diff_key($input, CHECKER_CATEGORIES)) {
        throw new InvalidArgumentException('Kategori tidak dikenali.');
    }
    // Phase 1 stored the owned motherboard as a model ID instead of a row.
    if (is_string($input['board'] ?? null)) {
        $id = $input['board'];
        $input['board'] = $id === '' ? [] : [['source'=>'owned', 'id'=>$id, 'qty'=>1]];
    }
    $build = $input + array_fill_keys(array_keys(CHECKER_CATEGORIES), []);
    foreach ($build as $category => $rows) {
        if (!is_array($rows) || !array_is_list($rows) ||
            (!in_array($category, ['ram','storage'], true) && count($rows) > 1)) {
            throw new InvalidArgumentException('Jumlah entri kategori tidak valid.');
        }
    }
    return $build;
}

function checkMemoryRows(array $ram, ?array $board): array
{
    $sticks = $capacity = 0;
    $issues = $unknown = $generations = [];
    $knownSize = true;
    foreach ($ram as [$model, $qty]) {
        $sticks += $qty * ($model['sticks'] ?? 0);
        $capacity += $qty * ($model['capacity'] ?? 0);
        $knownSize = $knownSize && isset($model['sticks'], $model['capacity']);
        if (($model['ddr'] ?? null) === 'Lainnya' || !isset($model['ddr'], $model['sticks'], $model['capacity'])) {
            $unknown[] = 'Sebagian spesifikasi RAM belum diketahui.';
        }
        if (isset($model['ddr'])) {
            $generations[$model['ddr']] = true;
            if (isset($board['ddr']) && $board['ddr'] !== $model['ddr']) {
                $issues[] = "{$model['name']} memakai {$model['ddr']}. Motherboard memakai {$board['ddr']}.";
            }
        }
    }
    if (count($generations) > 1) {
        $issues[] = 'Rakitan memuat beberapa generasi DDR yang membutuhkan jenis slot berbeda.';
    }
    if (!$ram) {
        $unknown[] = 'Tambahkan RAM untuk memeriksa kecocokan memori.';
    } elseif (!$board) {
        $unknown[] = 'Pilih motherboard untuk memeriksa RAM.';
    } elseif (($board['ddr'] ?? null) === 'Lainnya' || !isset($board['ddr'], $board['slots'], $board['capacity'])) {
        $unknown[] = 'Spesifikasi DDR, jumlah slot, atau batas kapasitas motherboard belum lengkap.';
    }
    if (isset($board['slots']) && $sticks > $board['slots']) {
        $issues[] = "$sticks modul membutuhkan lebih dari {$board['slots']} slot yang tersedia.";
    }
    if (isset($board['capacity']) && $capacity > $board['capacity']) {
        $issues[] = "Kapasitas RAM $capacity GB melampaui batas {$board['capacity']} GB.";
    }
    return compact('sticks', 'capacity', 'knownSize') + [
        'issues'=>array_values(array_unique($issues)), 'unknown'=>array_values(array_unique($unknown)),
        'status'=>$issues ? 'conflict' : ($unknown ? 'unknown' : 'match'),
    ];
}

function evaluateBuild(array $input, array $data): array
{
    $build = normalizeBuild($input);
    $total = $unpriced = $driveCount = $driveCapacity = 0;
    $knownDriveCapacity = true;
    $board = null;
    $ram = $stockUsed = [];
    foreach ($build as $category => $rows) {
        $multi = in_array($category, ['ram','storage'], true);
        $seen = [];
        foreach ($rows as $index => $row) {
            $source = $row['source'] ?? null;
            $id = $row['id'] ?? null;
            $qty = $row['qty'] ?? null;
            if (!is_string($id) || $id === '' || strlen($id) > 160 || !in_array($source, ['owned','cart'], true) ||
                !is_int($qty) || $qty < 1 || $qty > ($multi ? 99 : 1) || isset($seen["$source/$id"])) {
                throw new InvalidArgumentException('Pilihan atau jumlah komponen tidak valid.');
            }
            $seen["$source/$id"] = true;
            $listing = $data['listings'][$id] ?? null;
            $modelId = $source === 'owned' ? $id : ($listing['model'] ?? null);
            $model = $source === 'owned' ? ($data['hardware'][$id] ?? null) : listingModel($listing,$data['hardware']);
            $manual = null;
            if ($source === 'owned' && isset($row['manual'])) {
                if (!is_array($row['manual']) || !str_starts_with($id,'manual-')) throw new InvalidArgumentException('Identitas manual tidak valid.');
                [$model,$manual] = ownedModel($row['manual'],$category,$data['hardware']);
                $modelId = $manual['referenceId'];
            }
            if (($model['category'] ?? '') !== $category ||
                (!$manual && $source === 'owned' && $category !== 'ram' && !($category === 'board' && !empty($model['profile']))) ||
                ($source === 'cart' && !isset($data['cart'][$id]))) {
                throw new InvalidArgumentException('Sumber atau model komponen tidak tersedia.');
            }
            $build[$category][$index] = [
                'id'=>$id, 'source'=>$source, 'qty'=>$qty, 'category'=>$category,
                'entryId'=>"$category/$source/$id", 'productId'=>$source === 'owned' ? null : ($listing['productId'] ?? $id),
                'cartItemId'=>$source === 'cart' ? ($listing['cartItemId'] ?? null) : null,
                'referenceId'=>$modelId, 'inputMethod'=>'reference', 'name'=>$model['name'],
                'specs'=>$model, 'specificationSource'=>$manual ? 'manual' : ($modelId === null ? 'listing' : 'reference'),
                'unitPrice'=>$source === 'owned' ? null : $listing['price'],
            ];
            if ($manual) {
                $build[$category][$index]['manual'] = $manual;
                $build[$category][$index]['specs'] = $model;
                $build[$category][$index]['inputMethod'] = 'manual';
            }
            if ($source !== 'owned') {
                $stockUsed[$id] = ($stockUsed[$id] ?? 0) + $qty;
                if ((isset($listing['stock']) && $stockUsed[$id] > $listing['stock']) ||
                    ($source === 'cart' && $qty > ($data['cart'][$id] ?? 0))) {
                    throw new InvalidArgumentException('Jumlah melebihi isi keranjang atau stok. Perbarui keranjang terlebih dahulu.');
                }
                if (isset($listing['price'])) {
                    $total += $qty * $listing['price'];
                } else {
                    $unpriced += $qty;
                }
            }
            if ($category === 'board') $board = $model;
            if ($category === 'ram') $ram[] = [$model, $qty];
            if ($category === 'storage') {
                $driveCount += $qty;
                $driveCapacity += $qty * ($model['capacity'] ?? 0);
                $knownDriveCapacity = $knownDriveCapacity && isset($model['capacity']);
            }
        }
    }
    return checkMemoryRows($ram, $board) + compact('build','total','unpriced','driveCount','driveCapacity','knownDriveCapacity') +
        ['categories'=>count(array_filter($build))];
}

// Compatibility with Phase 1 PHP callers using the original entry point.
function evaluateMemory(array $build, array $data): array
{
    return evaluateBuild($build, $data);
}