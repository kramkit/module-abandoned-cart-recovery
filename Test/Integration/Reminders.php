<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Cron\Process;
use KramKit\AbandonedCartRecovery\Model\{Config, Mailer, Processor, Report, Requests, Storage};
use Magento\Framework\App\{Area, Bootstrap, MutableScopeConfig, ResourceConnection, State};
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\{ScopeInterface, StoreManagerInterface};
use Psr\Log\NullLogger;

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run only on a disposable Magento store with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_CRONTAB));
$resources = $om->get(ResourceConnection::class);
$storage = $om->get(Storage::class);
$db = $storage->db();
$customers = $resources->getTableName('customer_entity');
$quotes = $resources->getTableName('quote');
$orders = $resources->getTableName('sales_order');
$table = $storage->table();
foreach ([$customers, $quotes, $orders, $table] as $name) {
    if ($db->fetchOne($db->select()->from($name, 'COUNT(*)'))) {
        throw new RuntimeException('Use a fresh installation without customers, carts, orders or requests.');
    }
}
$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$storeId = (int)$store->getId();
$scope = $om->get(MutableScopeConfig::class);
$mode = static fn (int $value) => $scope->setValue(
    'kramkit_cart_recovery/general/mode', (string)$value, ScopeInterface::SCOPE_STORE, $storeId
);
$config = new Config($scope);
$requests = $om->create(Requests::class, ['config' => $config]);
$report = $om->create(Report::class, ['config' => $config]);

require __DIR__ . '/Support/MailSink.php';
$mailer = $om->create(Mailer::class, ['config' => $config, 'builders' => $builders, 'scope' => $scope]);
$processor = $om->create(Processor::class, ['mailer' => $mailer, 'config' => $config, 'logger' => new NullLogger()]);
$cron = new Process($storage, $processor, new NullLogger(), $config);
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$email = 'shopper@example.invalid';
$customer = null;
$ids = [];
try {
    $db->insert($customers, ['website_id' => (int)$store->getWebsiteId(), 'store_id' => $storeId,
        'email' => $email, 'firstname' => 'Renée', 'lastname' => 'Tanaka']);
    $customer = (int)$db->lastInsertId($customers);
    $make = static function () use ($db, $quotes, $storeId, $customer, $email, &$ids): int {
        $db->insert($quotes, ['store_id' => $storeId, 'customer_id' => $customer, 'customer_email' => $email,
            'is_active' => 1, 'items_count' => 1, 'items_qty' => 2]);
        return $ids[] = (int)$db->lastInsertId($quotes);
    };
    $request = static function (int $id) use ($requests, $storeId, $customer): string {
        $form = $requests->form($id, $customer, $storeId);
        return $requests->change($id, $customer, $storeId, $form['signature']);
    };
    $age = static function (int $id, int $days = 1) use ($db, $quotes, $table): void {
        $date = gmdate('Y-m-d H:i:s', time() - 86400 * $days);
        $db->update($quotes, ['updated_at' => $date], ['entity_id = ?' => $id]);
        $db->update($table, ['requested_at' => $date, 'due_at' => $date], ['quote_id = ?' => $id]);
    };
    $status = static fn (int $id) => $storage->request($id)['status'] ?? null;
    $a = $make();
    $check($config->mode($storeId) === Config::OFF && $config->delayMinutes($storeId) === 60, 'safe defaults');
    $check(!$requests->form($a, $customer, $storeId), 'no form in off mode');
    $check($report->read($storeId)['decisions'] === ['no_request' => 1], 'no automatic enrollment');
    $db->update($quotes, ['updated_at' => gmdate('Y-m-d H:i:s', time() - 7200)], ['entity_id = ?' => $a]);
    $idle = $report->read($storeId)['idle_by_minutes'];
    $check($idle[15]['carts'] === 1 && $idle[60] === ['carts' => 1, 'pending' => 0]
        && $idle[240]['carts'] === 0 && $idle[1440]['carts'] === 0, 'idle comparison without permission');
    $mode(Config::PREVIEW);
    $scope->setValue('kramkit_cart_recovery/general/mode', '1', ScopeInterface::SCOPE_STORE, $storeId + 1);
    $check(!$requests->form($a, $customer + 1, $storeId), 'wrong customer');
    $check(!$requests->form($a, $customer, $storeId + 1), 'wrong store');
    $old = $requests->form($a, $customer, $storeId);
    $check($request($a) === 'preview', 'preview request');
    try {
        $requests->change($a, $customer, $storeId, $old['signature']);
        $check(false, 'replayed form accepted');
    } catch (DomainException) {
        $check($status($a) === 'pending', 'replay refused');
    }
    $age($a);
    $cron->execute();
    $check($status($a) === 'preview' && !$sink->messages, 'preview never sends');
    $request($a);
    $age($a);
    $mode(Config::LIVE);
    $cron->execute();
    $check($status($a) === 'settings_changed' && !$sink->messages, 'preview never escalates');
    $check($request($a) === 'requested' && $request($a) === 'cancelled', 'request and withdraw');
    $age($a);
    $cron->execute();
    $check($status($a) === 'cancelled' && !$sink->messages, 'withdrawal wins');
    $request($a);
    $age($a);
    $db->update($quotes, ['updated_at' => gmdate('Y-m-d H:i:s')], ['entity_id = ?' => $a]);
    $cron->execute();
    $check($status($a) === 'pending' && $storage->request($a)['due_at'] > gmdate('Y-m-d H:i:s'), 'activity postpones');
    $age($a);
    $snapshot = $storage->request($a);
    $read = $report->read($storeId);
    $check($read['decisions'] === ['ready' => 1] && $read['requests'] === ['pending' => 1], 'decisions and totals');
    $check($read['idle_by_minutes'][1440] === ['carts' => 1, 'pending' => 1], 'pending subset in idle comparison');
    $check(!str_contains(json_encode($read), $email) && $storage->request($a) === $snapshot, 'private read-only report');
    $check(!str_contains(json_encode($snapshot), $email), 'no raw email in queue');
    $cron->execute();
    $cron->execute();
    $check($status($a) === 'submitted' && count($sink->messages) === 1, 'one handoff');
    $message = $sink->messages[0];
    $body = quoted_printable_decode($message->getBodyText());
    $check($message->getTo()[0]->getEmail() === $email, 'recipient');
    $check(str_contains($body, 'cartrecovery/cart/resume') && str_contains($body, 'Review my cart')
        && !str_contains($body, 'quote_id') && !str_contains($body, 'SID='), 'native return link');
    $check(!$requests->form($a, $customer, $storeId), 'no duplicate after submission');

    $b = $make();
    $request($b);
    $age($b);
    $db->insert($orders, ['store_id' => $storeId, 'quote_id' => $b, 'state' => 'pending_payment']);
    $cron->execute();
    $check($status($b) === 'checkout', 'pending order suppresses delivery');
    $c = $make();
    $request($c);
    $age($c);
    $db->update($customers, ['email' => 'changed@example.invalid'], ['entity_id = ?' => $customer]);
    $db->update($quotes, ['customer_email' => 'changed@example.invalid',
        'updated_at' => gmdate('Y-m-d H:i:s', time() - 86400)], ['entity_id = ?' => $c]);
    $cron->execute();
    $check($status($c) === 'changed', 'changed email suppressed');
    $db->update($customers, ['email' => $email], ['entity_id = ?' => $customer]);
    $multi = $make();
    $request($multi);
    $age($multi);
    $db->update($quotes, ['is_multi_shipping' => 1], ['entity_id = ?' => $multi]);
    $cron->execute();
    $check($status($multi) === 'checkout', 'multishipping is already in checkout');
    $d = $make();
    $request($d);
    $age($d);
    $sink->afterRender = static fn () => $request($d);
    $cron->execute();
    $check($status($d) === 'cancelled' && count($sink->messages) === 1, 'cancellation during rendering');
    $request($d);
    $age($d);
    $sink->fail = true;
    $cron->execute();
    $cron->execute();
    $check($status($d) === 'unknown' && count($sink->messages) === 2, 'timeout never retried');
    $e = $make();
    $request($e);
    $age($e, 15);
    $cron->execute();
    $check($status($e) === 'expired', 'expiry');
    $age($e, 31);
    $cron->execute();
    $check($status($e) === null && $status($a) === 'submitted', 'bounded retention');
    $age($a, 31);
    $age($d, 31);
    $cron->execute();
    $check(!$status($a) && !$status($d) && !$requests->form($a, $customer, $storeId)
        && !$requests->form($d, $customer, $storeId), 'claim survives request history cleanup');
    $f = $make();
    $request($f);
    $age($f);
    $scope->setValue('system/smtp/disable', '1', ScopeInterface::SCOPE_STORE, $storeId);
    $cron->execute();
    $check($status($f) === 'failed' && count($sink->messages) === 2, 'disabled mail cannot count as a submission');
    $g = $make();
    $request($g);
    $db->update($table, ['status' => 'sending', 'updated_at' => gmdate('Y-m-d H:i:s', time() - 1900)],
        ['quote_id = ?' => $g]);
    $cron->execute();
    $check($status($g) === 'unknown' && count($sink->messages) === 2, 'stopped workers leave reviewable outcomes');
} finally {
    if ($ids) {
        $db->delete($orders, ['quote_id IN (?)' => $ids]);
        $db->delete($quotes, ['entity_id IN (?)' => $ids]);
    }
    if ($customer) {
        $db->delete($customers, ['entity_id = ?' => $customer]);
    }
    $check(!$db->fetchOne($db->select()->from($table, 'COUNT(*)')), 'customer deletion clears reminder data');
    $check(!$db->fetchOne($db->select()->from($resources->getTableName('kramkit_cart_handoff'), 'COUNT(*)')),
        'quote deletion clears handoff markers');
}
echo "Passed $checks checks. Messages stayed in the test sink.\n";
