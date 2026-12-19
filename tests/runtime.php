<?php
declare(strict_types=1);

namespace app\common\sdk\stapleport;

use app\common\interface\PaymentInterface;
use app\common\interface\PayPluginInterface;
use app\model\admin\ChannelNotifyLog;
use app\model\admin\PayCallbackLog;
use app\model\payment\PayOrder;
use app\model\payment\PaymentRecoveryTask;
use app\repository\payment\config\PaymentChannelRepository;
use app\repository\payment\trade\BizOrderRepository;
use app\repository\payment\trade\PayOrderRepository;
use app\service\payment\config\PaymentTypeService;
use app\service\payment\order\PayOrderCallbackService;
use app\service\payment\order\PayOrderFeeService;
use app\service\payment\order\PayOrderLifecycleService;
use app\service\payment\order\PayOrderRiskControlService;
use app\service\payment\runtime\NotifyService;
use app\service\payment\runtime\PaymentPluginManager;
use app\service\payment\runtime\PaymentRecoveryTaskService;
use app\service\payment\runtime\PaymentRuntimeMaintenanceService;
use support\Request;

function inject(object $instance, array $properties): void
{
    foreach ($properties as $name=>$value) {
        (new \ReflectionProperty($instance,$name))->setValue($instance,$value);
    }
}

function exerciseRuntime(string $no, Request $request, bool $test): void
{
    global $db;
    $orders = new PayOrderRepository();
    $biz = $db->getConnection()->table('ma_biz_order');
    $biz->updateOrInsert(['biz_no'=>'B'.$no],['status'=>1,'paid_amount'=>0,'order_amount'=>666]);
    $manager = new class extends PaymentPluginManager {
        public function __construct() {}
        public function createByPayOrder(PayOrder $payOrder, bool $allowDisabled = true): PaymentInterface & PayPluginInterface
        {
            return $GLOBALS['plugin'];
        }
    };
    $logs = new class extends NotifyService {
        public array $callbacks = [];
        public function __construct() {}
        public function recordChannelNotify(array $input): ChannelNotifyLog { return new ChannelNotifyLog(); }
        public function recordPayCallback(array $input): ?PayCallbackLog
        {
            $this->callbacks[] = $input;
            return null;
        }
    };
    $fees = new class extends PayOrderFeeService {
        public int $count = 0;
        public function __construct() {}
        public function settleSuccessFee(PayOrder $payOrder, int $serviceFee, string $payNo, string $traceNo): int
        {
            return ++$this->count;
        }
    };
    $tasks = new class extends PaymentRecoveryTaskService {
        public int $count = 0;
        public function __construct() {}
        public function scheduleInCurrentTransaction(string $taskType, string $refNo, int $delaySeconds = 0,
            int $maxRetryCount = 0, int $priority = 0, bool $resetAttempts = false): PaymentRecoveryTask
        {
            $this->count++;
            return new PaymentRecoveryTask();
        }
    };
    $lifecycle = new class extends PayOrderLifecycleService {
        public int $events = 0;
        public function __construct() {}
        public function markPaySuccess(string $payNo, array $input = []): PayOrder
        {
            $event = false;
            $result = $this->markPaySuccessInCurrentTransaction($payNo,$input,$event);
            if ($event) $this->events++;
            return $result;
        }
    };
    inject($lifecycle, [
        'payOrderRepository'=>$orders, 'bizOrderRepository'=>new BizOrderRepository(),
        'payOrderFeeService'=>$fees, 'recoveryTaskService'=>$tasks,
    ]);
    $types = new class extends PaymentTypeService {
        public function __construct() {}
        public function resolveCodeById(int $id): string { return 'sp_collect'; }
    };
    $risk = new class extends PayOrderRiskControlService {
        public function __construct() {}
        public function isFrozen(PayOrder|array|null $payOrder): bool { return false; }
    };
    $runtime = (new \ReflectionClass(PaymentRuntimeMaintenanceService::class))->newInstanceWithoutConstructor();
    inject($runtime, [
        'payOrderRepository'=>$orders, 'payOrderLifecycleService'=>$lifecycle, 'paymentPluginManager'=>$manager,
        'paymentTypeService'=>$types,'payOrderRiskControlService'=>$risk,'notifyService'=>$logs,
    ]);
    $callback = new PayOrderCallbackService($logs,$manager,new PaymentChannelRepository(),$orders,$lifecycle);
    $db->getConnection()->transaction(function () use ($runtime,$no,$test,$callback,$request,$logs) {
        ok($runtime->syncPayOrderByQuery($no)['status'] === ($test ? 'pending' : 'success'));
        if (!$test) {
            ok($callback->handlePluginCallback($no,$request) === 'success');
            ok($logs->callbacks[0]['request_data'] === []);
            ok($runtime->syncPayOrderByQuery($no)['status'] === 'success');
        }
    });
    $count = (int)!$test;
    ok($fees->count === $count && $tasks->count === $count && $lifecycle->events === $count);
    ok($orders->findByPayNo($no)->callback_times === $count);
    ok($db->getConnection()->table('ma_biz_order')->where('biz_no','B'.$no)->value('paid_amount') === $count*666);
}
