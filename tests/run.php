<?php
declare(strict_types=1);

namespace app\common\sdk\stapleport;

use app\exception\PaymentException;
use app\exception\PaymentUncertainException;
use app\exception\UnsupportedPaymentOperationException;
use app\service\payment\order\PaymentPluginNotifyResultValidator;
use app\service\payment\order\PaymentPluginPayResultValidator;
use app\service\payment\order\PaymentPluginQueryResultValidator;
use support\Request;

if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/host.php';
require __DIR__.'/runtime.php';

final class Quote
{
    public static function fetch(string $currency, string $total): array
    {
        return ['amount'=>'1.00','label'=>$total.' '.$currency];
    }
}

final class Collect
{
    public static string $state = 'pending';
    public static int $creates = 0;
    public int $chain;
    public function __construct(private bool $test)
    {
        $this->chain = $this->test ? 78756 : 56;
    }

    public static function valid_treasury(string $address): bool
    {
        return (bool)preg_match('/^0x[a-f0-9]{40}$/D', $address);
    }

    public function create(string $treasury, string $channel, string $amount): array
    {
        return compact('treasury','channel','amount') + [
            'id'=>'test'.++self::$creates, 'chain'=>$this->chain, 'expires'=>time()+900, 'wallet'=>'0x'.str_repeat('a',40)
        ];
    }

    public function check(array $invoice, ?callable $observed = null): string
    {
        if (self::$state === 'partial-outage') {
            $observed();
            throw new \RuntimeException('One provider unavailable');
        }
        return self::$state;
    }
}

function ok(bool $test): void
{
    if (!$test) throw new \LogicException('Assertion failed');
    $GLOBALS['passed']++;
}

function rejects(callable $action, string $type = PaymentException::class): void
{
    try {
        $action();
    } catch (\Throwable $e) {
        if (!$e instanceof $type) throw $e;
        ok(true);
        return;
    }
    throw new \LogicException('Accepted invalid input');
}

$passed = 0;
function callback(string $no, string $proof, string $method = 'POST'): Request
{
    return new Request("$method /api/pay/$no/callback HTTP/1.1\r\nHost: pay.example.org\r\nX-Stapleport-Receipt: $proof\r\nContent-Length: 0\r\n\r\n");
}

function curl_init(string $url): string
{
    $GLOBALS['calls'][] = $url;
    return $url;
}

function curl_setopt_array(string $url, array $options): bool
{
    $GLOBALS['options'] = $options;
    return true;
}

function curl_exec(string $url): string
{
    global $plugin, $no, $options;
    if ($GLOBALS['retry']) return 'fail';
    $plugin->notify(callback($no, explode(': ', $options[CURLOPT_HTTPHEADER][0])[1]));
    return $plugin->notifySuccess();
}

function curl_getinfo(string $url, int $type): int
{
    return 200;
}

function validateResult(string $scene, array $data): void
{
    $validator = match ($scene) {
        'pay'=>PaymentPluginPayResultValidator::class,
        'query'=>PaymentPluginQueryResultValidator::class,
        'notify'=>PaymentPluginNotifyResultValidator::class,
    };
    $validated = $validator::make($data)->withScene($scene.'_result')->withException(PaymentException::class)->validate();
    ok($validated['status'] === $data['status']);
}

$dir = __DIR__.'/../stapleport-private';
if (!mkdir($dir, 0700)) throw new \RuntimeException('Use a fresh temporary copy');
$wallet = '0x'.str_repeat('a', 40);
$config = ['treasury'=>$wallet, 'channel_id'=>3, 'pay_type_id'=>2];
$plugin->init($config);
ok($plugin->getCode() === 'stapleport' && $plugin->getEnabledPayTypes() === ['sp_collect']);
rejects(fn()=>$plugin->close([]), UnsupportedPaymentOperationException::class);
rejects(fn()=>$plugin->refund([]), UnsupportedPaymentOperationException::class);
$no = 'PAY20261219000000123456';
$other = 'PAY20261219000000123457';
$expiry = time()+300;
$calls = [];
foreach (['test','bsc'] as $mode) {
    file_put_contents($dir.'/settings.php',"<?php return ['mode'=>'$mode','origin'=>'https://pay.example.org'];");
    $file = $dir.'/'.$mode.'.sqlite';
    touch($file);
    $test = $mode === 'test';
    $store = new Store($file, $wallet, $test);
    $order = payment($no,$expiry);
    $result = $plugin->payWithProductPreflight($order, function ($product) {
        ok($product === 'stapleport');
    });
    validateResult('pay',$result);
    $row = $store->transaction($no);
    $ref = $row['invoice']['id'];
    ok($row['terms']['total'] === '6.66' && $result['chan_order_no'] === $ref);
    ok($result['status'] === 'pending' && $result['paid_amount'] === null && $result['presentation']['pay_page'] === 'jump');
    ok($result['presentation']['pay_params']['url'] === 'https://pay.example.org/stapleport/checkout/'.$row['key'].'/');
    ok($plugin->pay(payment($no,$expiry,666,$ref)) === $result);
    rejects(fn()=>$plugin->pay(payment($other,$expiry,666,$ref)), PaymentUncertainException::class);
    rejects(fn()=>$plugin->pay(payment($no,$expiry,777)), PaymentUncertainException::class);
    rejects(fn()=>$plugin->pay(payment($no,time()-1)), PaymentUncertainException::class);
    $order = payment($no,$expiry,666,$ref);
    foreach (['pay_type_code'=>'alipay','amount'=>777,'merchant_id'=>2,'callback_url'=>'https://example.org'] as $key=>$wrong) {
        rejects(fn()=>$plugin->pay([$key=>$wrong]+$order), PaymentUncertainException::class);
    }
    $query = queryPayment($order,$ref);
    $pending = $plugin->query($query);
    validateResult('query',$pending);
    ok($pending['status'] === 'pending' && $pending['paid_amount'] === null);
    $receipt = Store::receipt($row,time());
    $request = callback($no,$receipt);
    rejects(fn()=>$plugin->notify($request));
    require __DIR__.'/host-state.php';
    $view = Store::resume($row['key'])->view($row['key'], $host);
    ok(!str_contains(json_encode($view), $row['proof']));
    ok($view['invoice']['expiresAt'] === $expiry*1000);
    $rotated = new Store($file, '0x'.str_repeat('d',40), $test);
    ok($rotated->transaction($no)['invoice']['treasury'] === $wallet);
    ok((new Store($file, '', $test))->transaction($no)['invoice']['treasury'] === $wallet);
    $original = file_get_contents($dir.'/settings.php');
    file_put_contents($dir.'/settings.php', str_replace($mode, $test ? 'bsc' : 'test', $original));
    rejects(fn()=>Store::settings(), \RuntimeException::class);
    file_put_contents($dir.'/settings.php', $original);
    Collect::$state = 'partial-outage';
    rejects(fn()=>$store->view($row['key'], $host), \RuntimeException::class);
    Collect::$state = 'pending';
    ok($store->status($row) === 'confirming');
    ok($store->view($row['key'], $host) === ['state'=>'confirming','test'=>$test]);
    Collect::$state = $test ? 'paid' : 'simulated';
    rejects(fn()=>$plugin->query($query), PaymentUncertainException::class);
    $plugin->init(['treasury'=>'0x'.str_repeat('d',40)] + $config);
    Collect::$state = $test ? 'simulated' : 'paid';
    $checked = $plugin->query($query);
    validateResult('query',$checked);
    ok($plugin->query($query) === $checked);
    rejects(fn()=>$plugin->notify(callback($no,$row['proof'])));
    rejects(fn()=>$plugin->notify(callback($no,Store::receipt($row,time()-121))));
    rejects(fn()=>$plugin->notify(callback($other,$receipt)));
    rejects(fn()=>$plugin->notify(callback($no,$receipt,'GET')));
    rejects(fn()=>$plugin->query(['chan_order_no'=>'wrong']+$query), PaymentUncertainException::class);
    $plugin->init(['channel_id'=>4]+$config);
    rejects(fn()=>$plugin->notify($request));
    $plugin->init($config);
    $sqlite = new \PDO('sqlite:'.$file);
    $sqlite->exec('UPDATE sp_orders SET checked=checked-5');
    exerciseRuntime($no,$request,$test);
    if ($test) {
        rejects(fn()=>$plugin->notify($request));
        ok($checked['status'] === 'pending' && $checked['paid_amount'] === null);
        ok($store->view($row['key'])['state'] === 'test_paid');
        ok(Store::scan() === 0 && $calls === []);
    } else {
        $accepted = $plugin->notify($request);
        validateResult('notify',$accepted);
        ok($accepted['pay_no'] === $no && $accepted['paid_amount'] === 666 && $accepted['status'] === 'success');
        ok($accepted['chan_order_no'] === $ref && $plugin->query($query) === $accepted);
        ok($plugin->notify($request) === $accepted);
        payment($no,$expiry,777,$ref);
        rejects(fn()=>$plugin->notify($request));
        payment($no,$expiry,666,$ref,2);
        ok($plugin->notify($request) === $accepted);
        $retry = true;
        ok(Store::scan() === 1 && $calls === [$order['callback_url']]);
        ok($options[CURLOPT_POSTFIELDS] === '' && !str_contains(json_encode($options),$row['proof']));
        $retry = false;
        ok(Store::scan() === 0 && count($calls) === 2);
        ok(Store::scan() === 0 && count($calls) === 2);
        $sqlite->exec('UPDATE sp_orders SET checked='.(int)$expiry);
        rejects(fn()=>$plugin->notify($request));
        ok($plugin->query($query)['status'] === 'unknown');
    }
    $late = $store->order(['transactionId'=>$other,'currency'=>'CNY','total'=>'6.66','deadline'=>time()-1],null);
    ok($store->status($late) === 'review');
    $terms = $late['terms'];
    $terms['transactionId'] = $other.'a';
    $empty = $store->order($terms,null);
    Collect::$state = 'pending';
    ok($store->status($empty) === 'expired');
    $terms['transactionId'] = $other.'b';
    $partial = $store->order($terms,null);
    Collect::$state = 'partial-outage';
    rejects(fn()=>$store->status($partial), \RuntimeException::class);
    Collect::$state = 'pending';
    ok($store->status($partial) === 'review');
    $plugin->init($config);
    Collect::$state = 'pending';
}
ok(Collect::$creates === 8);
echo "$passed checks passed\n";
