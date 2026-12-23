<?php
declare(strict_types=1);

namespace app\common\sdk\stapleport;

if (PHP_SAPI !== 'cli') exit;
$host = new \PDO('sqlite::memory:');
$host->exec('CREATE TABLE ma_pay_order(pay_no,biz_no,channel_id,channel_order_no,plugin_code,
    pay_type_id,trace_no,merchant_id,status,pay_amount,expire_at);
    CREATE TABLE ma_biz_order(biz_no,merchant_id,status,active_pay_no,order_amount,paid_amount,expire_at);
    CREATE TABLE ma_payment_type(id,code,enabled,status);
    CREATE TABLE ma_payment_channel(id,plugin_code,pay_type_id,enabled,status)');
$terms = $row['terms'];
$end = date('Y-m-d H:i:s', $expiry);
$host->prepare('INSERT INTO ma_pay_order VALUES(?,?,?,?,?,?,?,?,1,666,?)')
    ->execute([$no,$terms['biz'],$terms['channel'],$row['invoice']['id'],'stapleport','2',$terms['trace'] ?? 'trace','1',$end]);
$host->prepare('INSERT INTO ma_biz_order VALUES(?,?,1,?,666,0,?)')->execute([$terms['biz'],'1',$no,$end]);
$host->exec("INSERT INTO ma_payment_type VALUES('2','sp_collect',1,1)");
$host->prepare("INSERT INTO ma_payment_channel VALUES(?,'stapleport','2',1,1)")->execute([$terms['channel']]);
ok($store->view($row['key'], $host)['state'] === 'pending');
foreach ([
    'ma_pay_order SET status=2', 'ma_pay_order SET status=4', 'ma_biz_order SET status=5',
    'ma_pay_order SET pay_amount=777', 'ma_biz_order SET order_amount=777',
    "ma_pay_order SET expire_at='2000-01-01 00:00:00'", "ma_biz_order SET expire_at='2000-01-01 00:00:00'",
    "ma_biz_order SET active_pay_no='other'", "ma_pay_order SET channel_order_no='other'",
    "ma_pay_order SET channel_id='7'", "ma_pay_order SET plugin_code='other'",
    "ma_payment_channel SET plugin_code='other'", "ma_payment_type SET code='alipay'",
    "ma_payment_channel SET enabled=0,status=0", "ma_payment_type SET enabled=0,status=0",
] as $mutation) {
    $host->beginTransaction();
    $host->exec('UPDATE '.$mutation);
    ok($store->view($row['key'], $host) === ['state'=>'review','test'=>$test]);
    $host->rollBack();
}
rejects(fn()=>$store->view($row['key'], new \PDO('sqlite::memory:')), \PDOException::class);
