<?php
declare(strict_types=1);

use app\common\sdk\stapleport\Store;

if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/app/common/sdk/stapleport/bootstrap.php';
$lock = fopen(__DIR__.'/stapleport-private/scan.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(1);
exit(Store::scan());
