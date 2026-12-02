<?php
declare(strict_types=1);
require __DIR__ . '/lib/checker.php';
require __DIR__ . '/lib/cart.php';
require_once __DIR__.'/lib/analysis.php';
require_once __DIR__.'/lib/advice.php';
require __DIR__.'/lib/market-session.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD']!=='POST' || strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0]))!=='application/json') {
        throw new InvalidArgumentException('Gunakan permintaan POST JSON.');
    }
    $build = json_decode(file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($build)) {
        throw new InvalidArgumentException('Konfigurasi tidak valid.');
    }
    $data=checkerCatalog();
    $result=evaluateBuild($build,$data);
    $analysis=analyzeHardware($result['build']);
    $analysis['gaming']=gamingEvidence($result['build']);
    $analysis['recommendations']=replacementOptions($result['build'],$analysis,$data);
    echo json_encode($result+['analysis'=>$analysis,'cart'=>$data['cart']], JSON_THROW_ON_ERROR);
} catch (JsonException | InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(503);echo json_encode(['error'=>'Data keranjang belum dapat dimuat. Coba kembali.']);
}
