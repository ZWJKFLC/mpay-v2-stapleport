<?php
declare(strict_types=1);

use app\common\sdk\stapleport\Store;

require dirname(__DIR__, 2)."/app/common/sdk/stapleport/bootstrap.php";

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
if ($_SERVER['REQUEST_METHOD'] !== 'GET' ||
    !preg_match('~^/stapleport/(checkout|status)/([a-f0-9]{48})/$~D', $_SERVER['REQUEST_URI'], $m)) {
    http_response_code(404);
    exit;
}
if ($m[1] === 'checkout') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__.'/checkout.html');
    exit;
}
header('Content-Type: application/json');
try {
    $store = Store::resume($m[2]);
    echo json_encode($store->view($m[2]), JSON_THROW_ON_ERROR);
} catch (Throwable) {
    http_response_code(503);
    echo '{}';
}
