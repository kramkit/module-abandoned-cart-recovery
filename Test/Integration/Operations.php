<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Controller\Adminhtml\Operations\{Export, Index, Suppression};
use KramKit\AbandonedCartRecovery\Model\Campaign\{Permissions, Repository, Signatures};
use KramKit\AbandonedCartRecovery\Model\Channel\{Gateway, Registry};
use KramKit\AbandonedCartRecovery\Model\Operations\{Cohorts, Decisions, Filters, QueueHealth, Suppressions};
use KramKit\AbandonedCartRecovery\ViewModel\Operations\Dashboard;
use Laminas\Permissions\Acl\Role\GenericRole;
use Magento\Backend\Block\Template;
use Magento\Backend\Model\Menu\Config as MenuConfig;
use Magento\Framework\Acl\Builder;
use Magento\Framework\App\{Area, AreaList, Bootstrap, State};
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run only on a disposable Magento installation with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));
$om->get(AreaList::class)->getArea(Area::AREA_ADMINHTML)->load(Area::PART_DESIGN);

$repo = $om->get(Repository::class);
$db = $repo->db();
$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$storeId = (int)$store->getId();
$currency = $store->getBaseCurrencyCode();
$otherCurrency = $currency === 'EUR' ? 'GBP' : 'EUR';
$now = time();
$utc = static fn (int $delta): string => gmdate('Y-m-d H:i:s', $now + $delta);
$identifier = bin2hex(random_bytes(5));
$email = 'operations-' . $identifier . '@example.invalid';
$private = str_repeat('ab', 32);
$checks = 0;
$check = static function (bool $passed, string $name) use (&$checks): void {
    if (!$passed) {
        throw new RuntimeException('Failed check ' . $name);
    }
    ++$checks;
};
$cleanup = [];
$insert = static function (string $table, array $data, string $key) use ($repo, $db, &$cleanup): int|string {
    $table = $repo->native($table);
    $db->insert($table, $data);
    $id = $data[$key] ?? (int)$db->lastInsertId($table);
    $cleanup[] = [$table, $key, $id];
    return $id;
};
foreach (['customer_entity', 'sales_order', 'kramkit_cart_reminder', 'kramkit_cart_guest', 'kramkit_acr_assignment',
    'kramkit_acr_campaign', 'kramkit_acr_guest_series', 'kramkit_recovery_channel_block',
    'kramkit_recovery_channel_job'] as $table) {
    if ($db->fetchOne($db->select()->from($repo->native($table), 'COUNT(*)'))) {
        throw new RuntimeException('Use a disposable store with empty customer, order and recovery tables.');
    }
}

try {
    $otherStore = (int)$insert('store', ['code' => 'ops_' . $identifier, 'website_id' => $store->getWebsiteId(),
        'group_id' => $store->getGroupId(), 'name' => 'Operations fixture', 'is_active' => 1], 'store_id');
    $customer = static fn (string $address): int => (int)$insert('customer_entity', [
        'website_id' => $store->getWebsiteId(), 'store_id' => $storeId, 'group_id' => 1,
        'email' => $address, 'firstname' => 'Amélie', 'lastname' => 'García', 'is_active' => 1
    ], 'entity_id');
    $account = $customer($email);
    $second = $customer('other-' . $email);
    $holdout = $customer('holdout-' . $email);
    $cart = static fn (int $shop, ?int $owner): int => (int)$insert('quote', [
        'store_id' => $shop, 'customer_id' => $owner, 'customer_is_guest' => $owner === null,
        'customer_email' => $email, 'is_active' => 1, 'items_count' => 1, 'items_qty' => 1,
        'quote_currency_code' => $currency, 'base_currency_code' => $currency
    ], 'entity_id');
    $quote = $cart($storeId, $account);
    $guestQuote = $cart($storeId, null);
    $guestSeriesQuote = $cart($storeId, null);
    $otherQuote = $cart($otherStore, $account);
    $fixtureRequest = [
        'customer_id' => $account, 'recipient_key' => $private, 'mode' => 2, 'delay_minutes' => 60,
        'requested_at' => $utc(-3600), 'due_at' => $utc(-120), 'updated_at' => $utc(-600), 'status' => 'pending'
    ];
    $insert('kramkit_cart_reminder', ['store_id' => $storeId, 'quote_id' => $quote] + $fixtureRequest, 'quote_id');
    $insert('kramkit_cart_reminder', ['store_id' => $otherStore, 'quote_id' => $otherQuote] + $fixtureRequest, 'quote_id');
    $insert('kramkit_cart_guest', ['store_id' => $storeId, 'quote_id' => $guestQuote, 'status' => 'pending',
        'email_key' => $private, 'address_cipher' => $email, 'cart_key' => $private, 'grant_key' => $private,
        'stop_key' => $private, 'delay_minutes' => 60, 'requested_at' => $utc(-3600), 'verified_at' => $utc(-1800),
        'due_at' => $utc(600), 'expires_at' => $utc(86400)], 'quote_id');
    $insert('kramkit_acr_guest_series', ['store_id' => $storeId, 'quote_id' => $guestSeriesQuote, 'status' => 'pending',
        'email_key' => $private, 'recipient_key' => $private, 'address_cipher' => $email, 'cart_key' => $private,
        'policy_key' => $private, 'grant_key' => $private, 'step' => 1, 'requested_at' => $utc(-3600),
        'verified_at' => $utc(-1800), 'due_at' => $utc(-75), 'expires_at' => $utc(86400)], 'quote_id');
    $campaign = $insert('kramkit_acr_campaign', ['store_id' => $storeId, 'revision' => 1,
        'name' => 'Operations fixture', 'state' => 'published', 'draft' => '{}', 'published' => '{}'], 'campaign_id');
    $enrollment = $insert('kramkit_acr_enrollment', ['store_id' => $storeId, 'campaign_id' => $campaign, 'revision' => 1,
        'customer_id' => $account, 'quote_id' => $quote, 'recipient_key' => $private, 'consent_revision' => 1,
        'currency' => $currency, 'step' => 0, 'status' => 'pending', 'due_at' => $utc(-840),
        'enrolled_at' => $utc(-3600), 'updated_at' => $utc(-300)], 'enrollment_id');
    $insert('kramkit_acr_delivery', ['delivery_key' => $private, 'enrollment_id' => $enrollment,
        'campaign_id' => $campaign, 'recipient_key' => $private, 'step' => 0, 'channel' => 'email',
        'status' => 'unknown', 'cost' => 0, 'claimed_at' => $utc(-200), 'updated_at' => $utc(-100)], 'delivery_key');

    $insert('kramkit_recovery_channel_job', [
        'dispatch_id' => $private, 'store_id' => $storeId, 'customer_id' => $account, 'channel' => 'sms',
        'purpose' => 'verification', 'revision' => '1', 'endpoint_key' => $private, 'payload' => $email,
        'status' => 'queued', 'reason' => 'quota_wait', 'updated_at' => $utc(-100),
        'due_at' => $now - 30, 'expires_at' => $now + 86400
    ], 'dispatch_id');
    $insert('cron_schedule', ['job_code' => QueueHealth::JOBS['account'], 'status' => 'success',
        'scheduled_at' => $utc(-180), 'executed_at' => $utc(-178), 'finished_at' => $utc(-170),
        'messages' => $email], 'schedule_id');
    $insert('cron_schedule', ['job_code' => QueueHealth::JOBS['account'], 'status' => 'pending',
        'scheduled_at' => $utc(600)], 'schedule_id');
    $insert('cron_schedule', ['job_code' => QueueHealth::JOBS['campaign'], 'status' => 'error',
        'scheduled_at' => $utc(-15), 'executed_at' => $utc(-15), 'finished_at' => $utc(-10)], 'schedule_id');
    $insert('cron_schedule', ['job_code' => QueueHealth::JOBS['relay'], 'status' => 'running',
        'scheduled_at' => $utc(-1200), 'executed_at' => $utc(-1199)], 'schedule_id');
    $insert('cron_schedule', ['job_code' => QueueHealth::JOBS['guest_series'], 'status' => 'missed',
        'scheduled_at' => $utc(-900)], 'schedule_id');

    $assign = static function (int $shop, int $owner, string $code, string $arm, int $age, ?int $submission,
        ?int $returned, int $end) use ($insert, $campaign, $quote, $utc): void {
        $insert('kramkit_acr_assignment', ['store_id' => $shop, 'campaign_id' => $campaign, 'revision' => 1,
            'customer_id' => $owner, 'quote_id' => $quote, 'currency' => $code, 'arm' => $arm,
            'assigned_at' => $utc($age), 'window_end' => $utc($end),
            'first_submission_at' => $submission === null ? null : $utc($submission),
            'first_return_at' => $returned === null ? null : $utc($returned)], 'assignment_id');
    };
    $assign($storeId, $account, $currency, 'treatment', -7200, -1800, -900, 86400);
    $assign($storeId, $second, $otherCurrency, 'treatment', -7200, -3600, -1800, -100);
    $assign($storeId, $holdout, $currency, 'control', -3600, null, null, 86400);
    $assign($otherStore, $account, $currency, 'control', -3600, null, null, 86400);
    $order = static fn (int $shop, int $owner, string $code, string $state, int $at): int => (int)$insert('sales_order', [
        'store_id' => $shop, 'customer_id' => $owner, 'state' => $state, 'order_currency_code' => $code,
        'base_currency_code' => $currency, 'created_at' => $utc($at)
    ], 'entity_id');
    $order($storeId, $account, $currency, 'processing', -800);
    $order($storeId, $account, $currency, 'processing', -700);
    $order($storeId, $second, $otherCurrency, 'processing', -1900);
    $order($storeId, $second, $otherCurrency, 'canceled', -1200);
    $order($storeId, $second, $otherCurrency, 'processing', -20);
    $order($otherStore, $second, $otherCurrency, 'processing', -1500);
    $order($storeId, $second, $currency, 'processing', -1000);

    $health = $om->get(QueueHealth::class);
    $queues = $health->queues($storeId, $now);
    $check((int)$queues['account']['due'] === 1 && $queues['account']['oldest_due_seconds'] === 120
        && (int)$queues['guest']['queued'] === 1 && (int)$queues['guest']['due'] === 0
        && $queues['campaign']['oldest_due_seconds'] === 840 && $queues['guest_series']['oldest_due_seconds'] === 75
        && $queues['relay']['oldest_due_seconds'] === 30,
        'store-scoped waiting and overdue work with mixed timestamp formats');
    $cron = $health->cron($now);
    $check($cron['account']['health'] === 'recent' && $cron['account']['last_success'] === $utc(-170)
        && $cron['campaign']['health'] === 'attention' && $cron['relay']['health'] === 'stalled'
        && $cron['guest_series']['health'] === 'attention' && $cron['guest_series']['last_status'] === 'missed'
        && !str_contains(json_encode($cron, JSON_THROW_ON_ERROR), $email), 'cron health and private-log exclusion');

    $request = $om->get(HttpRequest::class);
    $filters = $om->get(Filters::class);
    $decisions = $om->get(Decisions::class);
    $query = static fn (): array => $filters->read($request, $now, $filters->stores());
    $request->setParam('store', (string)$storeId)->setParam('source', 'handoff')->setParam('status', 'unknown');
    $filter = $query();
    $rows = $decisions->read($filter, 50);
    $csv = $decisions->csv($filter)['contents'];
    $check(count($rows) === 1 && $rows[0]['channel'] === 'email' && (int)$rows[0]['revision'] === 1
        && !str_contains($csv, $private) && !str_contains($csv, $email) && str_contains($csv, 'unknown'),
        'handoff outcome, campaign revision and redacted CSV');
    $check(str_contains($csv, 'ref-' . $rows[0]['reference']) && !isset($rows[0]['record_id']),
        'display reference in export');
    $request->setParam('source', 'relay')->setParam('status', 'queued');
    $rows = $decisions->read($query(), 50);
    $check(count($rows) === 1 && $rows[0]['reason'] === 'quota_wait' && $rows[0]['due_at'] === $utc(-30)
        && !str_contains(json_encode($rows, JSON_THROW_ON_ERROR), $private), 'redacted relay reason and due time');
    $request->setParam('source', 'guest')->setParam('status', 'pending');
    $rows = $decisions->read($query(), 50);
    $check(count($rows) === 1 && $rows[0]['recorded_at'] === $utc(-3600) && $rows[0]['updated_at'] === null
        && $rows[0]['due_at'] === $utc(600) && !str_contains(json_encode($rows, JSON_THROW_ON_ERROR), $private),
        'retained guest reminder decision and request-time basis');
    $request->setParam('source', 'guest_series');
    $filter = $query();
    $rows = $decisions->read($filter, 50);
    $csv = $decisions->csv($filter)['contents'];
    $check(count($rows) === 1 && (int)$rows[0]['step'] === 1 && $rows[0]['channel'] === 'email'
        && $rows[0]['due_at'] === $utc(-75) && !str_contains($csv, $private) && !str_contains($csv, $email),
        'guest marketing series has its own redacted queue decision and download');
    $request->setParam('source', 'account')->setParam('status', 'failed');
    $check($decisions->read($query(), 50) === [], 'decision status filter');
    $request->setParam('status', '')->setParam('from', gmdate('Y-m-d', $now - 32 * 86400));
    $check($query()['range'] === null, 'maximum UTC calendar date range');
    $request->setParam('from', gmdate('Y-m-d', $now - 6 * 86400))->setParam('store', '0');
    $check($decisions->read($query(), 50) === [], 'invalid store never returns decisions');
    $request->setParam('store', (string)$storeId);
    $cohorts = $om->get(Cohorts::class);
    $counts = $cohorts->read($storeId, $query()['range'], $now);
    $check($counts[$currency] === ['assigned' => 2, 'submitted' => 1, 'returned' => 1, 'ordered' => 1, 'complete' => 0]
        && $counts[$otherCurrency] === ['assigned' => 1, 'submitted' => 1, 'returned' => 1, 'ordered' => 0, 'complete' => 1],
        'cohort deduplication, holdout, store and currency filters, order sequence and attribution window');
    $prior = $cohorts->read($storeId, [$now - 3 * 86400, $now - 2 * 86400], $now);
    $check($prior[$currency] === array_fill_keys(['assigned', 'submitted', 'returned', 'ordered', 'complete'], 0),
        'configured currency with zero assignments');

    $acl = $om->get(Builder::class)->getAcl();
    $acl->addRole(new GenericRole('operations-fixture'));
    $acl->allow('operations-fixture', Index::ADMIN_RESOURCE);
    $menu = $om->get(MenuConfig::class)->getMenu()->get(Index::ADMIN_RESOURCE);
    $check($menu && str_contains($menu->getAction(), 'kramkit_recovery/operations/index')
        && $acl->hasResource(Export::ADMIN_RESOURCE) && $acl->hasResource(Suppression::ADMIN_RESOURCE)
        && !$acl->isAllowed('operations-fixture', Export::ADMIN_RESOURCE)
        && !$acl->isAllowed('operations-fixture', Suppression::ADMIN_RESOURCE), 'operations menu and independent ACLs');
    $access = new class implements AuthorizationInterface {
        public array $allowed = [Index::ADMIN_RESOURCE];
        public function isAllowed($resource, $privilege = null)
        {
            return in_array($resource, $this->allowed, true);
        }
    };
    $view = $om->create(Dashboard::class, ['authorization' => $access]);
    $layout = $om->get(LayoutInterface::class);
    $render = static fn (): string => $layout->createBlock(Template::class)
        ->setTemplate('KramKit_AbandonedCartRecovery::operations/dashboard.phtml')->setViewModel($view)->toHtml();
    $request->setParam('from', gmdate('Y-m-d', $now - 3 * 86400))
        ->setParam('to', gmdate('Y-m-d', $now - 2 * 86400));
    $html = $render();
    $check(str_contains($html, 'Queues and Cron') && str_contains($html, 'Requested guest reminders')
        && str_contains($html, 'Verified guest marketing series')
        && str_contains($html, '0 / 0 (no eligible records)')
        && !str_contains($html, 'Download Decision CSV') && !str_contains($html, 'Email Suppressions')
        && !str_contains($html, $email) && !str_contains($html, $private), 'view-only role and private-data exclusion');
    $request->setParam('from', gmdate('Y-m-d', $now - 6 * 86400))->setParam('to', gmdate('Y-m-d', $now));
    $export = $om->get(Export::class);
    $suppression = $om->get(Suppression::class);
    foreach ([$export, $suppression] as $action) {
        $authorization = new ReflectionProperty($action, '_authorization');
        $authorization->setValue($action, $access);
        $allowed = new ReflectionMethod($action, '_isAllowed');
        $check(!$allowed->invoke($action), 'additional controller permission required');
        $access->allowed[] = $action::ADMIN_RESOURCE;
        $check($allowed->invoke($action), 'controller permission granted');
    }
    $html = $render();
    $check(str_contains($html, 'Download Decision CSV') && str_contains($html, 'Email Suppressions'),
        'privileged controls render');
    $response = $om->create(HttpResponse::class);
    $export->execute()->renderResult($response);
    $check(str_contains($response->getHeader('Content-Disposition')->getFieldValue(), 'attachment')
        && str_contains($response->getBody(), 'next_due_at_utc'), 'CSV response is a browser download');

    $blocks = $om->get(Suppressions::class);
    $gateway = $om->get(Gateway::class);
    $registry = $om->get(Registry::class);
    $signatures = $om->get(Signatures::class);
    foreach ([$email, 'other-' . $email, 'holdout-' . $email] as $address) {
        $cleanup[] = [$registry->table('block'), 'block_key', $registry->endpointKey('email', $address)];
        $cleanup[] = [$registry->table('block'), 'block_key', $registry->endpointKey('service_email', $address)];
        $cleanup[] = [$repo->table('recipient'), 'recipient_key', $signatures->recipient($address)];
    }
    $cleanup[] = [$registry->table('block'), 'block_key', $registry->accountKey($account)];
    $request->setPostValue(['intent' => 'marketing_opt_out', 'email' => strtoupper($email),
        'form_key' => 'invalid', 'confirm' => '1']);
    $suppression->execute();
    $check(!in_array(true, $blocks->lookup($email), true), 'invalid form key cannot suppress by address');
    $request->setPostValue('form_key', $om->get(FormKey::class)->getFormKey());
    $request->setPostValue('confirm', '');
    $suppression->execute();
    $check(!in_array(true, $blocks->lookup($email), true), 'missing confirmation cannot suppress by address');
    $request->setPostValue('confirm', '1');
    $suppression->execute();
    $check($blocks->lookup($email) === ['service' => false, 'guest_request' => false,
        'marketing_email' => true, 'campaign_opt_out' => true]
        && $gateway->emailAllowed($otherStore, $email)
        && $registry->job($private)['status'] === 'suppressed' && $registry->job($private)['payload'] === null,
        'normalized confirmed marketing opt-out stops matching account relay and preserves requested email');
    $blocks->block('other-' . $email, 'service_opt_out');
    $check(!$gateway->emailAllowed($otherStore, 'OTHER-' . strtoupper($email))
        && !$blocks->lookup('other-' . $email)['marketing_email'], 'permanent request opt-out is independent');
    $blocks->block('holdout-' . $email, 'hard_bounce');
    $blocks->block('holdout-' . $email, 'hard_bounce');
    $check(!$gateway->emailAllowed($otherStore, 'holdout-' . $email)
        && $blocks->lookup('holdout-' . $email)['marketing_email']
        && !$blocks->lookup('holdout-' . $email)['campaign_opt_out'], 'idempotent hard bounce blocks both email purposes');
    $request->setPostValue(['intent' => 'lookup', 'email' => $email, 'form_key' => $om->get(FormKey::class)->getFormKey()]);
    $suppression->execute();
    $messages = $om->get(\Magento\Framework\Message\ManagerInterface::class)->getMessages(true)->getItems();
    $text = implode(' ', array_map(static fn ($item): string => (string)$item->getText(), $messages));
    $check(str_contains($text, 'Marketing email') && str_contains($text, 'Blocked') && !str_contains($text, $email),
        'lookup displays scope without echoing the submitted address');
} finally {
    foreach (array_reverse($cleanup) as [$table, $key, $value]) {
        $db->delete($table, [$key . ' = ?' => $value]);
    }
}
echo "Passed $checks recovery operations checks.\n";
