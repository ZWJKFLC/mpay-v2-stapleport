<?php
declare(strict_types=1);

use app\common\sdk\stapleport\Store;
use app\service\payment\runtime\PaymentPluginFactoryService;
use Illuminate\Database\Capsule\Manager;

if (PHP_SAPI !== 'cli') exit;
date_default_timezone_set('Asia/Shanghai');
$loader = require getenv('MPAY_ROOT').'/vendor/autoload.php';
$loader->addPsr4('app\\', dirname(__DIR__).'/app', true);

if (!function_exists('container_make')) {
    function container_make(string $class, array $params): object
    {
        return new $class(...$params);
    }
}

Webman\Config::load(__DIR__.'/config');
$db = new Manager();
$db->addConnection(['driver'=>'sqlite','database'=>':memory:']);
$db->bootEloquent();
$db->getConnection()->statement('CREATE TABLE ma_pay_order (
    id INTEGER PRIMARY KEY, pay_no TEXT UNIQUE, biz_no TEXT, trace_no TEXT, merchant_id INTEGER, channel_id INTEGER,
    pay_type_id INTEGER, plugin_code TEXT, pay_amount INTEGER, status INTEGER, expire_at TEXT, channel_order_no TEXT, channel_trade_no TEXT,
    created_at TEXT, updated_at TEXT, paid_at TEXT, ext_json TEXT, callback_times INTEGER DEFAULT 0,
    callback_status INTEGER, channel_error_code TEXT, channel_error_msg TEXT, service_fee_status INTEGER, settlement_status INTEGER
)');
$db->getConnection()->statement('CREATE TABLE ma_biz_order (
    id INTEGER PRIMARY KEY, biz_no TEXT UNIQUE, trace_no TEXT, order_amount INTEGER, paid_amount INTEGER,
    status INTEGER, paid_at TEXT, active_pay_no TEXT, created_at TEXT, updated_at TEXT
)');
$factory = new ReflectionClass(PaymentPluginFactoryService::class);
$plugin = $factory->getMethod('instantiatePlugin')->invoke($factory->newInstanceWithoutConstructor(), 'StapleportPayment');

function payment(string $no, int $expiry, int $amount = 666, string $ref = '', int $status = 1): array
{
    global $db;
    [$origin] = Store::settings();
    $base = ['pay_no'=>$no, 'biz_no'=>'B'.$no, 'trace_no'=>'T'.$no, 'merchant_id'=>1, 'pay_type_id'=>2];
    $db->getConnection()->table('ma_pay_order')->updateOrInsert(['pay_no'=>$no], $base + [
        'pay_amount'=>$amount, 'channel_id'=>3, 'plugin_code'=>'stapleport', 'status'=>$status,
        'ext_json'=>json_encode(['payment_context'=>['pay_type'=>'sp_collect','pay_product'=>'stapleport','pay_action'=>'checkout']]),
        'expire_at'=>date('Y-m-d H:i:s', $expiry), 'channel_order_no'=>$ref,
    ]);
    return $base + ['pay_type_code'=>'sp_collect','amount'=>$amount,'callback_url'=>$origin.'/api/pay/'.$no.'/callback'];
}

function queryPayment(array $order, string $ref): array
{
    unset($order['merchant_id'], $order['callback_url']);
    return $order + ['chan_order_no'=>$ref, 'chan_trade_no'=>'', 'pay_product'=>'stapleport','pay_action'=>'checkout'];
}
