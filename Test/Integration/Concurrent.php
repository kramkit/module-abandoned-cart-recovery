<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Model\{Config, Mailer, Processor, Requests, Storage};
use Magento\Framework\App\{Area, Bootstrap, MutableScopeConfig, ResourceConnection, State};
use Magento\Store\Model\{ScopeInterface, StoreManagerInterface};

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable Magento installation with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$storeId = (int)$store->getId();
$scope = $om->get(MutableScopeConfig::class);
$scope->setValue('kramkit_cart_recovery/general/mode', '2', ScopeInterface::SCOPE_STORE, $storeId);
$config = new Config($scope);
$storage = $om->get(Storage::class);
$db = $storage->db();
$resources = $om->get(ResourceConnection::class);
$customers = $resources->getTableName('customer_entity');
$quotes = $resources->getTableName('quote');
$email = 'parallel@example.invalid';

if (isset($argv[1])) {
    $id = (int)$argv[1];
    if (($storage->cart($id)['email'] ?? null) !== $email) {
        throw new RuntimeException('Missing synthetic customer.');
    }
    $mailer = new class extends Mailer {
        public function __construct()
        {
        }

        public function send(int $storeId, string $email, callable $claim): void
        {
            // Both workers must pass the read and render phase before either can commit the claim.
            fwrite(STDOUT, "ready\n");
            if (fgets(STDIN) !== "claim\n") {
                throw new RuntimeException('Missing test signal.');
            }
            fwrite(STDOUT, $claim() ? "claimed\n" : "skipped\n");
        }
    };
    $om->create(Processor::class, ['config' => $config, 'mailer' => $mailer])->process($id);
    exit(0);
}
foreach ([$customers, $quotes, $storage->table()] as $table) {
    if ($db->fetchOne($db->select()->from($table, 'COUNT(*)'))) {
        throw new RuntimeException('Use an empty store.');
    }
}
$workers = [];
$customer = $id = null;
try {
    $db->insert($customers, ['website_id' => $store->getWebsiteId(), 'store_id' => $storeId, 'email' => $email]);
    $customer = (int)$db->lastInsertId($customers);
    $past = gmdate('Y-m-d H:i:s', time() - 86400);
    $db->insert($quotes, ['customer_id' => $customer, 'store_id' => $storeId, 'customer_email' => $email,
        'items_count' => 1, 'items_qty' => 1, 'updated_at' => $past]);
    $id = (int)$db->lastInsertId($quotes);
    $requests = $om->create(Requests::class, ['config' => $config]);
    $requests->change($id, $customer, $storeId, $requests->form($id, $customer, $storeId)['signature']);
    $db->update($storage->table(), ['requested_at' => $past, 'due_at' => $past], ['quote_id = ?' => $id]);
    for ($i = 0; $i < 2; ++$i) {
        $process = proc_open([PHP_BINARY, __FILE__, (string)$id], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start a test worker.');
        }
        $workers[] = [$process, $pipes[0], $pipes[1]];
        stream_set_timeout($pipes[1], 30);
    }
    foreach ($workers as [, , $output]) {
        if (fgets($output) !== "ready\n") {
            throw new RuntimeException('A worker failed to reach the claim boundary.');
        }
    }
    foreach ($workers as [, $input]) {
        fwrite($input, "claim\n");
    }
    $outcomes = [];
    foreach ($workers as [, , $output]) {
        $outcomes[] = fgets($output);
    }
    sort($outcomes);
    if ($outcomes !== ["claimed\n", "skipped\n"]) {
        throw new RuntimeException('Expected exactly one handoff.');
    }
} finally {
    foreach ($workers as [$worker, $input, $output]) {
        fclose($input);
        fclose($output);
        proc_close($worker);
    }
    $submitted = $id && $storage->request($id)['status'] === 'submitted';
    if ($id) {
        $db->delete($quotes, ['entity_id = ?' => $id]);
    }
    if ($customer) {
        $db->delete($customers, ['entity_id = ?' => $customer]);
    }
}
if (!$submitted) {
    throw new RuntimeException('The final request was not submitted.');
}
echo "Two independent workers reached the claim boundary. Exactly one submitted.\n";
