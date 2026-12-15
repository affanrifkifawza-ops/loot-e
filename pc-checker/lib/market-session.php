<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/auth.php';
header('Cache-Control: private, no-store');
$api=in_array(basename($_SERVER['SCRIPT_NAME']),['check.php','cart-action.php'],true);
if (!isLoggedIn()) {
    if (!$api) {header('Location: login.php?redirect=pc-checker.php');exit;}
    http_response_code(401);header('Content-Type: application/json');echo json_encode(['error'=>'Sesi berakhir. Silakan masuk kembali.']);exit;
}
define('CHECKER_STORAGE_SCOPE',hash('sha256',__DIR__.'|'.getCurrentUser()['id'].'|'.session_id()));
if ($api && !hash_equals(CHECKER_STORAGE_SCOPE,$_SERVER['HTTP_X_CHECKER_SCOPE'] ?? '')) {
    http_response_code(409);header('Content-Type: application/json');echo json_encode(['error'=>'Sesi berubah. Buka kembali Anti-Bottleneck.']);exit;
}
