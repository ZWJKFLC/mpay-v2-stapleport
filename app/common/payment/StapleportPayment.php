<?php
declare(strict_types=1);

namespace app\common\payment;

use app\common\base\BasePayment;
use app\common\constant\TradeConstant;
use app\common\sdk\stapleport\Store;
use app\exception\PaymentException;
use app\exception\PaymentUncertainException;
use app\exception\UnsupportedPaymentOperationException;
use app\model\payment\PayOrder;
use support\Request;

final class StapleportPayment extends BasePayment
{
    protected array $paymentInfo = [
        'code'=>'stapleport', 'name'=>'Stapleport Collect', 'version'=>'0.1.2',
        'author'=>'ZWJKFLC', 'link'=>'https://github.com/ZWJKFLC',
        'pay_types'=>['sp_collect'],
        'config_schema'=>[[
            'type'=>'input', 'field'=>'treasury', 'title'=>'收款钱包地址', 'value'=>'',
            'props'=>['placeholder'=>'填写自己控制的 EVM 公钥地址，切勿填写私钥'],
            'validate'=>[['required'=>true,'message'=>'请填写收款钱包地址']],
        ]],
    ];

    private function context(string $no, ?array $order, bool $pay = false): array
    {
        if (!preg_match('/^PAY[0-9]{20}$/D', $no)) throw new \RuntimeException();
        $model = PayOrder::query()->where('pay_no', $no)->firstOrFail();
        $cents = $model->pay_amount;
        $deadline = $model->expire_at->getTimestamp();
        $ref = (string)$model->channel_order_no;
        [$origin, $file, $test] = Store::settings();
        if ($model->pay_no !== $no || $model->plugin_code !== $this->getCode()
            || $model->channel_id !== $this->getConfig('channel_id')
            || $model->pay_type_id !== $this->getConfig('pay_type_id')
            || !is_int($cents) || $cents < 1 || $model->merchant_id < 1
            || !in_array($model->status, [TradeConstant::ORDER_STATUS_PAYING,TradeConstant::ORDER_STATUS_SUCCESS], true)
            || ($pay && ($model->status !== TradeConstant::ORDER_STATUS_PAYING || $deadline <= time()))) {
            throw new \RuntimeException();
        }
        if ($order !== null && (($order['pay_type_code'] ?? '') !== 'sp_collect'
            || ($order['pay_type_id'] ?? null) !== $model->pay_type_id
            || ($order['biz_no'] ?? null) !== $model->biz_no
            || ($order['trace_no'] ?? null) !== $model->trace_no
            || ($order['amount'] ?? null) !== $cents
            || ($pay && (($order['merchant_id'] ?? null) !== $model->merchant_id
                || ($order['callback_url'] ?? null) !== $origin.'/api/pay/'.$no.'/callback'))
            || (!$pay && (($order['chan_order_no'] ?? '') !== $ref
                || !in_array($order['pay_product'] ?? '', ['', 'stapleport'], true))))) {
            throw new \RuntimeException();
        }
        $terms = [
            'transactionId'=>$no, 'currency'=>'CNY', 'total'=>sprintf('%d.%02d', intdiv($cents,100), $cents%100),
            'cents'=>$cents, 'deadline'=>$deadline, 'channel'=>$model->channel_id, 'type'=>$model->pay_type_id,
            'biz'=>$model->biz_no, 'merchant'=>$model->merchant_id, 'trace'=>$model->trace_no,
        ];
        $store = new Store($file, strtolower(trim((string)$this->getConfig('treasury'))), $test);
        return [$store, $terms, $ref, $test, $origin];
    }

    public function pay(array $order): array
    {
        try {
            [$store, $terms, $ref, , $origin] = $this->context($order['pay_no'], $order, true);
            $this->preparePayProduct('stapleport');
            $row = $store->order($terms, $ref === '' ? null : $ref);
            return $this->pendingPaymentResult($order, [
                'pay_type'=>'sp_collect', 'pay_product'=>'stapleport', 'pay_action'=>'checkout', 'pay_page'=>'jump',
                'pay_params'=>['url'=>$origin.'/stapleport/checkout/'.$row['key'].'/'],
                'chan_order_no'=>$row['invoice']['id'],
            ]);
        } catch (\Throwable) {
            throw new PaymentUncertainException('请核对收款配置、汇率和原支付单，勿重复支付');
        }
    }

    private function result(string $no, ?array $query, string $receipt = ''): array
    {
        [$store, $terms, $ref, $test] = $this->context($no, $query);
        $row = $store->transaction($no);
        if (!$row || $row['terms'] !== $terms || ($ref !== '' && $row['invoice']['id'] !== $ref)) {
            throw new \RuntimeException();
        }
        if ($query === null) {
            if ($test || !preg_match('/^([0-9]{10})\.[a-f0-9]{64}$/D', $receipt, $match)
                || abs(time()-(int)$match[1]) > 120
                || !hash_equals(Store::receipt($row, (int)$match[1]), $receipt)) throw new \RuntimeException();
        } else {
            $store->status($row);
            $row = $store->transaction($no);
        }
        $paid = !$test && $row['state'] === 'paid' && $row['checked'] > 0
            && $row['checked'] < min($terms['deadline'], $row['invoice']['expires']);
        if (!$paid && $query === null) throw new \RuntimeException();
        $unpaid = in_array($row['state'], ['expired','review','paid'], true) ? 'unknown' : 'pending';
        return [
            'status'=>$paid ? 'success' : $unpaid, 'pay_no'=>$no, 'paid_amount'=>$paid ? $terms['cents'] : null,
            'chan_order_no'=>$row['invoice']['id'], 'chan_trade_no'=>'',
            'paid_at'=>$paid ? date('Y-m-d H:i:s', $row['checked']) : null,
        ];
    }

    public function query(array $order): array
    {
        try {
            return $this->result($order['pay_no'], $order);
        } catch (\Throwable) {
            throw new PaymentUncertainException('请核对支付单和收款状态');
        }
    }

    public function notify(Request $request): array
    {
        try {
            if ($request->method() !== 'POST'
                || !preg_match('~^/api/pay/(PAY[0-9]{20})/callback$~D', $request->path(), $match)) {
                throw new \RuntimeException();
            }
            return $this->result($match[1], null, (string)$request->header('x-stapleport-receipt'));
        } catch (\Throwable) {
            throw new PaymentException('无法确认收款');
        }
    }

    public function notifySuccess(): string
    {
        return 'success';
    }

    public function notifyFail(): string
    {
        return 'fail';
    }

    public function close(array $order): array
    {
        throw new UnsupportedPaymentOperationException('不支持关单');
    }

    public function refund(array $order): array
    {
        throw new UnsupportedPaymentOperationException('不支持退款');
    }
}
