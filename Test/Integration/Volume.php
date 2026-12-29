<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Cron\Process;
use KramKit\AbandonedCartRecovery\Model\{Binding, Config, Mailer, Processor, Report, Storage};
use Magento\Framework\App\{Area, Bootstrap, MutableScopeConfig, ResourceConnection, State};
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\{ScopeInterface, StoreManagerInterface};
use Psr\Log\NullLogger;

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable' || getenv('REMINDER_VOLUME') !== '100000') {
    throw new RuntimeException('Require disposable, empty Magento and REMINDER_VOLUME=100000. Stop cron and consumers.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_CRONTAB));
$resources = $om->get(ResourceConnection::class);
$storage = $om->get(Storage::class);
$binding = $om->get(Binding::class);
$db = $storage->db();
$customers = $resources->getTableName('customer_entity');
$quotes = $resources->getTableName('quote');
$table = $storage->table();
foreach ([$customers, $quotes, $resources->getTableName('sales_order'), $table] as $name) {
    if ($db->fetchOne($db->select()->from($name, 'COUNT(*)'))) {
        throw new RuntimeException('Use a fresh installation without customers, carts, orders or requests.');
    }
}
$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$storeId = (int)$store->getId();
$scope = $om->get(MutableScopeConfig::class);
$scope->setValue('kramkit_cart_recovery/general/mode', '2', ScopeInterface::SCOPE_STORE, $storeId);
$config = new Config($scope);
$delay = $config->delayMinutes($storeId);
$report = $om->create(Report::class, ['config' => $config]);
$mailer = new class extends Mailer {
    public array $accepted = [];
    public int $duplicates = 0;
    public function __construct()
    {
    }

    public function send(int $storeId, string $email, callable $claim): void
    {
        if ($claim()) {
            $this->duplicates += (int)isset($this->accepted[$email]);
            $this->accepted[$email] = true;
        }
    }
};
$processor = $om->create(Processor::class, compact('mailer', 'config'));
$cron = new Process($storage, $processor, new NullLogger(), $config);
$now = gmdate('Y-m-d H:i:s');
$past = gmdate('Y-m-d H:i:s', time() - ($delay + 1) * 60);
$prefix = bin2hex(random_bytes(8)) . '-';
$run = static function (callable $work): float {
    $start = hrtime(true);
    $work();
    return round((hrtime(true) - $start) / 1e6, 2);
};
try {
    for ($batch = 0; $batch < 100; ++$batch) {
        $accounts = $carts = $requests = [];
        for ($i = 1; $i <= 1000; ++$i) {
            $id = $batch * 1000 + $i;
            $email = $prefix . $id . '@example.invalid';
            $carts[] = ['entity_id' => $id, 'store_id' => $storeId, 'is_active' => 1, 'items_count' => 1,
                'items_qty' => 1, 'customer_is_guest' => (int)($id > 10000), 'customer_email' => $email,
                'customer_id' => $id <= 10000 ? $id : null, 'updated_at' => $past];
            if ($id > 10000) {
                continue;
            }
            $accounts[] = ['entity_id' => $id, 'website_id' => (int)$store->getWebsiteId(), 'store_id' => $storeId,
                'email' => $email, 'firstname' => 'Test', 'lastname' => 'Shopper'];
            $requests[] = ['quote_id' => $id, 'customer_id' => $id, 'store_id' => $storeId,
                'recipient_key' => $binding->recipient(end($carts) + ['email' => $email]), 'mode' => 2,
                'delay_minutes' => $delay, 'requested_at' => $past, 'due_at' => $now, 'updated_at' => $past,
                'status' => 'pending'];
        }
        if ($accounts) {
            $db->insertMultiple($customers, $accounts);
        }
        $db->insertMultiple($quotes, $carts);
        if ($requests) {
            $db->insertMultiple($table, $requests);
        }
    }
    $due = $db->select()->from($table, 'quote_id')->where('status = ?', 'pending')
        ->where('due_at <= ?', $now)->order(['due_at ASC', 'quote_id ASC'])->limit(100);
    $sample = $storage->carts()->where('q.store_id = ?', $storeId)->where('q.is_active = 1')
        ->order(['q.updated_at DESC', 'q.entity_id DESC'])->limit(Report::LIMIT);
    foreach (['due' => $due, 'sample' => $sample] as $name => $query) {
        $plan = $db->fetchAll('EXPLAIN ' . $query);
        echo $name . ' ' . json_encode(array_map(static fn ($row) => array_intersect_key($row,
            array_flip(['table','type','key','rows','Extra'])), $plan), JSON_THROW_ON_ERROR) . PHP_EOL;
    }
    $times = [];
    for ($i = 0; $i < 20; ++$i) {
        $times[] = $run(fn () => $report->read($storeId));
    }
    sort($times);
    echo "Report median {$times[9]} ms, p95 {$times[18]} ms.\n";
    $batches = [];
    $elapsed = $run(static function () use ($cron, $run, &$batches): void {
        for ($i = 0; $i < 100; ++$i) {
            $batches[] = $run($cron->execute(...));
        }
    });
    $cron->execute();
    sort($batches);
    $result = $report->read($storeId);
    if ($mailer->duplicates || count($mailer->accepted) !== 10000 || ($result['requests']['submitted'] ?? 0) !== 10000
        || $result['active_carts_sampled'] !== Report::LIMIT) {
        throw new RuntimeException('Queue mismatch. ' . json_encode($result['requests']));
    }
    printf("10000 distinct sink handoffs, 0 duplicates. %.2f s, batch p95 %.2f ms, PHP peak %.1f MiB.\n",
        $elapsed / 1000, $batches[94], memory_get_peak_usage(true) / 1048576);
} finally {
    $db->delete($quotes, ['customer_email LIKE ?' => $prefix . '%']);
    $db->delete($customers, ['email LIKE ?' => $prefix . '%']);
    foreach ([$quotes, $customers, $table] as $name) {
        if ($db->fetchOne($db->select()->from($name, 'COUNT(*)'))) {
            throw new RuntimeException('Volume fixtures did not clean up.');
        }
    }
}
