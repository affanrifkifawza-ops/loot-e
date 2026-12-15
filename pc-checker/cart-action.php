<?php
declare(strict_types=1);
require __DIR__.'/lib/checker.php';
require __DIR__.'/lib/cart.php';
require_once __DIR__.'/lib/analysis.php';
require __DIR__.'/lib/market-session.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD']!=='POST' || strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0]))!=='application/json') throw new InvalidArgumentException('Permintaan tidak dikenali.');
    $request=json_decode(file_get_contents('php://input'),true,32,JSON_THROW_ON_ERROR);
    if (($request['action'] ?? null) !== 'read') throw new InvalidArgumentException('Anti-Bottleneck hanya dapat membaca keranjang.');
    $data=checkerCatalog();
    echo json_encode(['cart'=>$data['cart'],'listings'=>$data['listings']],JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException|JsonException $e) {
    http_response_code(422);
    echo json_encode(['error'=>$e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(503);echo json_encode(['error'=>'Data keranjang belum dapat dimuat. Coba kembali.']);
}
