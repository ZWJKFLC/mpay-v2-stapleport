<?php
declare(strict_types=1);

use app\common\sdk\stapleport\Host;
use app\common\sdk\stapleport\Store;

if (PHP_SAPI !== 'cli') exit;
ini_set('display_errors', '0');
require __DIR__.'/app/common/sdk/stapleport/bootstrap.php';

try {
    if (PHP_INT_SIZE < 8 || !extension_loaded('curl') || !extension_loaded('pdo_sqlite') || !extension_loaded('pdo_mysql')) {
        throw new RuntimeException();
    }
    [, $file, $test] = Store::settings();
    if (!is_file($file) || !is_readable($file) || !is_writable($file) || !is_writable(dirname($file))) {
        throw new RuntimeException();
    }
    $probe = [
        'terms'=>['transactionId'=>'P'.bin2hex(random_bytes(16)), 'merchant'=>'probe', 'app'=>'probe',
            'currency'=>'USD','total'=>'0.01','deadline'=>time()+60],
        'invoice'=>['id'=>'probe','chain'=>$test?78756:56],
    ];
    if (Host::open(Host::connect(), $probe)) throw new RuntimeException();
    echo 'Stapleport 0.1.2 ', $test?'test':'bsc', " preflight OK\n";
} catch (Throwable) {
    fwrite(STDERR, "Preflight failed. Check PHP extensions, private directory, mode, open orders and host access.\n");
    exit(1);
}
