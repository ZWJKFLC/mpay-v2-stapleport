<?php
declare(strict_types=1);

namespace app\common\sdk\stapleport;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class Host
{
    public static function connect(): PDO
    {
        $root = dirname(__DIR__, 4);
        require_once $root.'/vendor/autoload.php';
        if (is_file($root.'/.env')) \Dotenv\Dotenv::createUnsafeMutable($root)->load();
        $cfg = (require $root.'/config/database.php')['connections']['mysql'];
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $cfg['host'], $cfg['port'], $cfg['database']);
        return new PDO($dsn, $cfg['username'], $cfg['password'],
            [PDO::ATTR_TIMEOUT=>3, PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION] + $cfg['options']);
    }

    public static function open(PDO $db, array $order): bool
    {
        $terms = $order['terms'];
        $q = $db->prepare("SELECT p.pay_no,p.biz_no,p.channel_id,p.channel_order_no,p.plugin_code,
                p.expire_at,p.pay_amount,t.code,c.plugin_code AS channel_plugin,
                p.pay_type_id,p.merchant_id,p.trace_no,
                b.order_amount,b.active_pay_no,b.expire_at AS biz_expiry
            FROM ma_pay_order p
            JOIN ma_biz_order b ON b.biz_no=p.biz_no
            JOIN ma_payment_type t ON t.id=p.pay_type_id
            JOIN ma_payment_channel c ON c.id=p.channel_id
            WHERE p.pay_no=? AND p.status=1 AND b.status=1 AND t.status=1 AND c.status=1
                AND c.pay_type_id=p.pay_type_id AND b.merchant_id=p.merchant_id AND b.paid_amount=0");
        $q->execute([$terms['transactionId']]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $tz = new DateTimeZone('Asia/Shanghai');
        return $row && $row['pay_no'] === $terms['transactionId'] && $row['active_pay_no'] === $terms['transactionId']
            && $row['channel_order_no'] === $order['invoice']['id'] && (string)$row['channel_id'] === (string)$terms['channel']
            && $row['plugin_code'] === 'stapleport' && $row['channel_plugin'] === 'stapleport' && $row['code'] === 'sp_collect'
            && (int)$row['pay_amount'] === $terms['cents'] && (int)$row['order_amount'] === $terms['cents']
            && $row['biz_no'] === $terms['biz'] && $row['trace_no'] === $terms['trace']
            && (int)$row['merchant_id'] === $terms['merchant'] && (int)$row['pay_type_id'] === $terms['type']
            && $row['expire_at'] && $row['biz_expiry'] && $terms['deadline'] > time()
            && (new DateTimeImmutable($row['expire_at'], $tz))->getTimestamp() === $terms['deadline']
            && (new DateTimeImmutable($row['biz_expiry'], $tz))->getTimestamp() > time();
    }
}
