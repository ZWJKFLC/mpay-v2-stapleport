<?php
declare(strict_types=1);

namespace app\common\sdk\stapleport;

if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../app/common/sdk/stapleport/bootstrap.php';

function ok(bool $test): void
{
    if (!$test) throw new \LogicException('Assertion failed');
    $GLOBALS['passed']++;
}

function rejects(callable $action): void
{
    try {
        $action();
    } catch (\RuntimeException) {
        ok(true);
        return;
    }
    throw new \LogicException('Invalid payment accepted');
}

function curl_init(string $url): object
{
    return (object)['url'=>$url,'options'=>[]];
}

function curl_setopt_array(object $handle, array $options): bool
{
    $handle->options = $options;
    return true;
}

function curl_setopt(object $handle, int $key, mixed $value): bool
{
    $handle->options[$key] = $value;
    return true;
}

function curl_getinfo(object $handle, int $type): int
{
    return 200;
}

function word(string $hex): string
{
    return str_pad($hex,64,'0',STR_PAD_LEFT);
}

function rpc(array $request): mixed
{
    global $order, $height, $received, $badBlock;
    $params = $request['params'];
    if ($request['method'] === 'eth_getBlockByNumber') {
        $number = $params[0] === 'finalized' ? $height : $params[0];
        $hash = $badBlock && $number === '0x1' ? 'f' : substr($number,2);
        return ['number'=>$number, 'hash'=>'0x'.word($hash), 'timestamp'=>'0x'.dechex(time())];
    }
    $address = word(substr($order['wallet_address'],2));
    $total = word(dechex($received));
    return match ($request['method']) {
        'eth_chainId'=>'0x'.dechex($order['chain_id']),
        'web3_sha3'=>$order['path'],
        'eth_getCode'=>'0x6000',
        'eth_call'=>'0x'.match (substr($params[0]['data'],0,10)) {
            '0xe51a9fea'=>word('1'),
            '0xe79bd9dd'=>$address,
            '0x313ce567'=>word('12'),
            '0x25b9516b'=>implode('',[
                word('20'),word('1'),word('20'),word('40'),$total,word('1'),substr($order['path'],2),
                word(substr($order['token']['address'],2)),$address,$total,word('0'),$total,
            ]),
        },
    };
}

function curl_exec(object $handle): bool
{
    global $order,$hub,$override,$outage;
    $api = str_starts_with((string)parse_url($handle->url,PHP_URL_PATH), '/v1/');
    if ($outage === ($api?'api':'rpc')) throw new \RuntimeException('Offline');
    $body = json_decode($handle->options[CURLOPT_POSTFIELDS] ?? 'null',true);
    $data = match (parse_url($handle->url,PHP_URL_PATH)) {
        '/v1/chains'=>['success'=>true,'chains'=>[[
            'chain_id'=>$order['chain_id'],'status'=>'active','source'=>'builtin','contracts'=>['Imputations'=>$hub],
        ]]],
        '/v1/orders', '/v1/orders/fixture'=>['success'=>true,'order'=>$override+$order],
        '', null, '/'=>array_map(static fn($req)=>[
            'id'=>$req['id'],'jsonrpc'=>'2.0','result'=>rpc($req),
        ], $body),
    };
    $json = json_encode($data, JSON_THROW_ON_ERROR);
    return $handle->options[CURLOPT_WRITEFUNCTION]($handle,$json) === strlen($json);
}

$passed = 0;
$rate = ['base'=>'CNY','quote'=>'USD','date'=>gmdate('Y-m-d'),'rate'=>'0.15'];
ok(Quote::convert('CNY','6.66',$rate)['amount'] === '1.00');
ok(Quote::convert('CNY','0.01',$rate)['amount'] === '0.01');
rejects(fn()=>Quote::convert('CNY','0.00',$rate));
rejects(fn()=>Quote::convert('CNY','6.666',$rate));
rejects(fn()=>Quote::convert('CNY','6.66',['date'=>'2000-01-01']+$rate));
foreach ([true,false] as $test) {
    $collect = new Collect($test);
    $height = '0x1';
    $received = 7;
    $target = 1000000000000000007;
    $override = [];
    $badBlock = false;
    $hub = $test ? '0xc8e7104416d30bd58782d373ec59b4d4066fc8f1' : '0x16c171e909c29d86267150f004bdd26a6b0d2743';
    $order = [
        'id'=>'fixture','kind'=>'order','chain_id'=>$test ? 78756 : 56, 'channel'=>str_repeat('c',32),
        'treasury'=>'0x'.str_repeat('a',40),'wallet_address'=>'0x'.str_repeat('b',40),'path'=>'0x'.word('4'),
        'token'=>['decimals'=>18,'is_native'=>$test,
            'address'=>$test ? '0x'.str_repeat('0',40) : '0x55d398326f99059ff775485246999027b3197955'],
        'expect_amount'=>'1000000000000000000','received_base'=>'7','live_received'=>'7','status'=>'pending',
        'created_at'=>['ms'=>time()*1000], 'expires_at'=>['ms'=>(time()+600)*1000],
    ];
    $invoice = $collect->create($order['treasury'],$order['channel'],'1.00');
    ok($invoice['baseline'] === '7' && $collect->check($invoice) === 'pending');
    foreach (['api','rpc'] as $outage) {
        $received = 8;
        $order['live_received'] = '8';
        $seen = false;
        $mark = static function () use (&$seen) { $seen = true; };
        rejects(fn()=>$collect->check($invoice,$mark));
        ok($seen);
    }
    $outage = null;
    $received = 7;
    $order['live_received'] = '7';
    $order['status'] = 'funded';
    ok($collect->check($invoice) === 'confirming');
    $order['live_received'] = (string)$target;
    ok($collect->check($invoice) === 'confirming');
    $received = $target;
    rejects(fn()=>$collect->check($invoice));
    $height = '0x2';
    ok($collect->check($invoice) === ($test ? 'simulated' : 'paid'));
    $received--;
    ok($collect->check($invoice) === 'confirming');
    $received += 2;
    ok($collect->check($invoice) === 'review');
    $received = $target;
    $badBlock = true;
    rejects(fn()=>$collect->check($invoice));
    $badBlock = false;
    foreach (['chain_id'=>1,'wallet_address'=>$order['treasury'],'received_base'=>'0','expect_amount'=>'1',
        'treasury'=>$order['wallet_address'],'token'=>['address'=>'0x'.str_repeat('e',40)]+$order['token']] as $key=>$wrong) {
        $override = [$key=>$wrong];
        rejects(fn()=>$collect->check($invoice));
    }
}
echo "$passed Collect checks passed\n";
