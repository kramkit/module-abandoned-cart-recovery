<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Cron\Campaigns;
use KramKit\AbandonedCartRecovery\Model\Campaign\{
    Audience, DeliveryGuard, Mailer, Permissions, Processor, Publication, Queue, Repository, Rules, Signatures
};
use KramKit\AbandonedCartRecovery\Model\Channel\Gateway;
use KramKit\AbandonedCartRecovery\Model\Economics\Ledger;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Model\Indexer\Stock;
use Magento\Framework\App\{Area, Bootstrap, MutableScopeConfig, State};
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\Registry;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\{SourceItemsDeleteInterface, SourceItemsSaveInterface};
use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\Store\Model\{ScopeInterface, StoreManagerInterface};
use Psr\Log\NullLogger;

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run only against a disposable Magento installation with background workers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_CRONTAB));
$repo = $om->get(Repository::class);
$db = $repo->db();
$stores = $om->get(StoreManagerInterface::class);
$store = $stores->getDefaultStoreView();
$stores->setCurrentStore($store);
$storeId = (int)$store->getId();
$customers = $repo->native('customer_entity');
$quotes = $repo->native('quote');
$items = $repo->native('quote_item');
$orders = $repo->native('sales_order');
$campaigns = $repo->table('campaign');
$assignments = $repo->native(Ledger::ASSIGNMENT);
$designs = $repo->native(Ledger::DESIGN);
$blocks = $om->get(\KramKit\AbandonedCartRecovery\Model\Channel\Registry::class)->table('block');
foreach ([$customers, $quotes, $orders, $campaigns, $assignments, $designs, $blocks] as $table) {
    if ($db->fetchOne($db->select()->from($table, 'COUNT(*)'))) {
        throw new RuntimeException('Use a fresh installation without customers, carts, orders or campaigns.');
    }
}
$scope = $om->get(MutableScopeConfig::class);
$scope->setValue('system/smtp/disable', '0', ScopeInterface::SCOPE_STORE, $storeId);
$scope->setValue('general/locale/timezone', 'America/New_York', ScopeInterface::SCOPE_STORE, $storeId);
require __DIR__ . '/Support/MailSink.php';
$mailer = $om->create(Mailer::class, ['builders' => $builders, 'scope' => $scope]);
$publication = $om->create(Publication::class, ['mailer' => $mailer]);
$processor = $om->create(Processor::class, ['mailer' => $mailer, 'logger' => new NullLogger()]);
$permissions = $om->get(Permissions::class);
$signatures = $om->get(Signatures::class);
$queue = $om->get(Queue::class);
$guard = $om->get(DeliveryGuard::class);
$audience = $om->get(Audience::class);
$cron = new Campaigns($repo, $audience, $queue, $processor, new NullLogger(),
    $om->get(\KramKit\AbandonedCartRecovery\Model\Config::class));
$settings = $om->get(Rules::class)->preset(true);
$settings['quiet_start'] = $settings['quiet_end'] = '00:00';
$settings['frequency_limit'] = 4;
$settings['steps'][0]['delay_minutes'] = $settings['steps'][1]['delay_minutes'] = 15;
$settings['steps'][0]['conditions']['min_items'] = 2;
$settings['steps'][0]['otherwise'] = 1;
$ids = $accountIds = $orderIds = $campaignIds = $recipientKeys = [];
$checks = 0;
$sku = 'campaign-item-' . bin2hex(random_bytes(5));
$productName = 'Canvas carryall';
$product = $om->create(Product::class);
$productResource = $om->get(ProductResource::class);
$source = $om->get(SourceItemInterfaceFactory::class)->create();
$source->setSourceCode($om->get(DefaultSourceProviderInterface::class)->getCode());
$source->setSku($sku);
$sourceSaved = false;
$setStock = static function (float $qty) use ($om, $product, $source, &$sourceSaved): void {
    $source->setQuantity($qty);
    $source->setStatus($qty > 0 ? 1 : 0);
    $om->get(SourceItemsSaveInterface::class)->execute([$source]);
    $sourceSaved = true;
    $om->get(Stock::class)->executeRow((int)$product->getId());
};

$check = static function (bool $pass, string $label) use (&$checks): void {
    if (!$pass) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$make = static function (string $name, int $qty = 2) use (
    $db, $customers, $quotes, $items, $store, $storeId, &$ids, &$accountIds, &$recipientKeys, $signatures, $product
): array {
    $email = $name . '@example.invalid';
    $db->insert($customers, ['website_id' => (int)$store->getWebsiteId(), 'store_id' => $storeId,
        'email' => $email, 'firstname' => 'Renée', 'lastname' => 'Tanaka']);
    $customer = $accountIds[] = (int)$db->lastInsertId($customers);
    $db->insert($quotes, ['store_id' => $storeId, 'customer_id' => $customer, 'customer_email' => $email,
        'quote_currency_code' => 'EUR', 'is_active' => 1, 'customer_is_guest' => 0, 'items_count' => 1,
        'items_qty' => $qty, 'subtotal' => 42.12, 'created_at' => Repository::utc(time() - 10800)]);
    $quote = $ids[] = (int)$db->lastInsertId($quotes);
    $db->insert($items, ['quote_id' => $quote, 'store_id' => $storeId, 'product_id' => (int)$product->getId(),
        'product_type' => 'simple', 'qty' => $qty, 'sku' => 'historic-sku', 'name' => 'Historic product title']);
    $recipientKeys[] = $signatures->recipient($email);
    return [$quote, $customer, $email];
};
$choose = static function (array $fixture) use ($permissions, $storeId): string {
    $form = $permissions->form($fixture[0], $fixture[1], $storeId);
    return $permissions->change($fixture[0], $fixture[1], $storeId, $form['operation'], $form['signature']);
};
$age = static function (array $fixture) use ($db, $repo, $quotes, $storeId): void {
    $date = Repository::utc(time() - 7200);
    $db->update($quotes, ['updated_at' => $date], ['entity_id = ?' => $fixture[0]]);
    $db->update($repo->table('consent'), ['changed_at' => $date],
        ['store_id = ?' => $storeId, 'customer_id = ?' => $fixture[1]]);
};
$publish = static function (int $id) use ($repo, $publication, $db, $campaigns, $storeId): void {
    $row = $repo->get($id);
    $revision = (int)$row['revision'];
    $publication->compare($storeId, $id, $revision);
    $publication->test($storeId, $id, $revision, 'seed@example.invalid');
    $repo->publish($storeId, $id, $revision, $repo->get($id)['audience_summary']['key']);
    $db->update($campaigns, ['started_at' => Repository::utc(time() - 9000)], ['campaign_id = ?' => $id]);
};
$enrollment = static fn (array $fixture) => $repo->row('enrollment', 'quote_id', $fixture[0]);

try {
    $product->setStoreId(0)->setWebsiteIds([(int)$store->getWebsiteId()])
        ->setAttributeSetId($product->getDefaultAttributeSetId())->setTypeId('simple')->setSku($sku)->setUrlKey($sku)
        ->setName($productName)->setPrice(21.06)->setWeight(1)->setStatus(1)->setVisibility(4)->setTaxClassId(0)
        ->setStockData(['qty' => 30, 'is_in_stock' => 1, 'use_config_manage_stock' => 0, 'manage_stock' => 1,
            'use_config_backorders' => 0, 'backorders' => 0]);
    $productResource->save($product);
    $setStock(30);

    $first = $make('first');
    $check($permissions->form($first[0], $first[1], $storeId) === null, 'no marketing form before campaign creation');
    $id = $campaignIds[] = $repo->save($storeId, 0, 0, 'Cart follow-up', $settings);
    try {
        $repo->publish($storeId, $id, 1, '');
        $check(false, 'missing review did not prevent publication');
    } catch (DomainException) {
        $check($repo->get($id)['state'] === 'draft', 'missing review prevents publication');
    }
    $check($permissions->form($first[0], $first[1] + 1, $storeId) === null, 'wrong owner cannot opt in');
    $check($choose($first) === 'allowed', 'store-scoped permission');
    $oldForm = $permissions->form($first[0], $first[1], $storeId);
    $check($choose($first) === 'withdrawn' && $choose($first) === 'allowed', 'withdraw and fresh opt-in');
    try {
        $permissions->change($first[0], $first[1], $storeId, $oldForm['operation'], $oldForm['signature']);
        $check(false, 'stale consent form accepted');
    } catch (DomainException) {
        $check($permissions->current($storeId, $first[1])['revision'] == 3, 'stale consent form rejected');
    }
    $age($first);
    $cron->execute();
    $check(!$enrollment($first) && !$sink->messages, 'draft never queues or sends');

    $publish($id);
    $check(count($sink->messages) === 2 && $sink->messages[0]->getTo()[0]->getEmail() === 'seed@example.invalid',
        'series submitted to seed inbox only');
    $cron->execute();
    $cron->execute();
    $firstRow = $enrollment($first);
    $check($firstRow['status'] === 'pending' && (int)$firstRow['step'] === 1 && count($sink->messages) === 3,
        'first email submitted once and second step scheduled');
    $activity = $om->get(\KramKit\AbandonedCartRecovery\ViewModel\Campaign\Admin::class)->activity($id);
    $check(count($activity) === 1 && (int)$activity[0]['total'] === 1 && $activity[0]['status'] === 'submitted'
        && $activity[0]['channel'] === 'email' && (int)$activity[0]['revision'] === 1, 'campaign delivery totals');
    $message = $sink->messages[2];
    $body = quoted_printable_decode($message->getBodyText());
    $check($message->getTo()[0]->getEmail() === $first[2] && str_contains($body, 'cartrecovery/campaign/resume')
        && str_contains($body, 'cartrecovery/campaign/unsubscribe'), 'native rendering and recipient binding');
    $check(str_contains($body, $productName) && !str_contains($body, 'Historic product title')
        && !str_contains($body, 'historic-sku'), 'native email shows live catalog content only');
    $delivery = $db->fetchRow($db->select()->from($repo->table('delivery'))
        ->where('enrollment_id = ?', $firstRow['enrollment_id']));
    $check($guard->context($storeId, $first[1] + 100, $delivery['delivery_key'], false) === null,
        'different customer cannot use the return context');
    $db->update($repo->table('delivery'), ['updated_at' => Repository::utc(time() - 1000)],
        ['delivery_key = ?' => $delivery['delivery_key']]);
    $db->update($campaigns, ['recipient_cap' => 1], ['campaign_id = ?' => $id]);
    $queue->set((int)$firstRow['enrollment_id'], 'pending', ['due_at' => Repository::utc(time() - 30)]);
    $cron->execute();
    $check($enrollment($first)['status'] === 'pending' && $enrollment($first)['due_at'] > Repository::utc()
        && count($sink->messages) === 3, 'rolling recipient cap defers the next step');
    $db->update($campaigns, ['recipient_cap' => 4], ['campaign_id = ?' => $id]);
    $token = $signatures->token('unsubscribe', $storeId, $firstRow['recipient_key']);
    $check($permissions->knownToken($storeId, $token) && $permissions->current($storeId, $first[1]),
        'looking up unsubscribe link does not withdraw consent');
    $check(!$permissions->unsubscribe($storeId + 1, $token) && $permissions->unsubscribe($storeId, $token)
        && $permissions->unsubscribe($storeId, $token) && !$permissions->current($storeId, $first[1]),
        'permanent unsubscribe is scoped and idempotent');
    $queue->set((int)$firstRow['enrollment_id'], 'pending', ['due_at' => Repository::utc(time() - 30)]);
    $cron->execute();
    $check($enrollment($first)['status'] === 'permission' && count($sink->messages) === 3,
        'permanent choice suppresses next step');

    $second = $make('purchase');
    $choose($second);
    $age($second);
    $queue->enroll($repo->get($id), $second[0], time());
    $db->insert($orders, ['store_id' => $storeId, 'quote_id' => 0, 'state' => 'pending_payment',
        'customer_email' => $second[2], 'customer_id' => $second[1]]);
    $orderIds[] = (int)$db->lastInsertId($orders);
    $cron->execute();
    $check($enrollment($second)['status'] === 'purchased' && count($sink->messages) === 3,
        'purchase on another cart wins at send time');

    $canceled = $make('canceled-purchase');
    $choose($canceled);
    $age($canceled);
    $campaign = $repo->get($id);
    $decision = static fn () => $audience->base($audience->quote($canceled[0]), $campaign, $campaign['published'], time());
    $db->insert($orders, ['store_id' => $storeId, 'quote_id' => 0, 'state' => 'canceled',
        'customer_email' => $canceled[2], 'customer_id' => $canceled[1]]);
    $canceledOrder = $orderIds[] = (int)$db->lastInsertId($orders);
    $check($decision()['reason'] === 'eligible', 'canceled order from a different quote preserves eligibility');
    $db->update($orders, ['quote_id' => $canceled[0]], ['entity_id = ?' => $canceledOrder]);
    $check($decision()['reason'] === 'purchased', 'any order from this quote prevents contact');
    $db->update($quotes, ['reserved_order_id' => 'test-reserved'], ['entity_id = ?' => $canceled[0]]);
    $check($decision()['reason'] === 'checkout', 'reserved checkout prevents contact');

    $third = $make('edit');
    $choose($third);
    $age($third);
    $queue->enroll($repo->get($id), $third[0], time());
    $repo->pause($storeId, $id, 1);
    $cron->execute();
    $check($enrollment($third)['status'] === 'revision' && count($sink->messages) === 3,
        'pause supersedes already enrolled steps');
    $settings['steps'][0]['delay_minutes'] = 30;
    $repo->save($storeId, $id, 2, 'Updated follow-up', $settings);
    $check(!$repo->get($id)['seed_at'] && !$repo->get($id)['audience_summary'], 'edits clear the publication gates');
    $publish($id);
    $cron->execute();
    $check(count($sink->messages) === 5, 'republish does not restart an existing cart');

    $fourth = $make('branch', 1);
    $choose($fourth);
    $age($fourth);
    $db->update($quotes, ['updated_at' => Repository::utc(time() - 1200)], ['entity_id = ?' => $fourth[0]]);
    $sink->afterRender = static fn () => $choose($fourth);
    $cron->execute();
    $branchRow = $enrollment($fourth);
    $check($branchRow && (int)$branchRow['step'] === 1 && $branchRow['status'] === 'suppressed'
        && count($sink->messages) === 5, 'first matching branch renders without another wait and rechecks consent');

    $fifth = $make('bounce');
    $choose($fifth);
    $age($fifth);
    $queue->enroll($repo->get($id), $fifth[0], time());
    $om->get(Gateway::class)->blockEmail($fifth[2]);
    $cron->execute();
    $check($enrollment($fifth)['status'] === 'channel' && count($sink->messages) === 5, 'hard bounce suppresses email');

    $sixth = $make('ambiguous');
    $choose($sixth);
    $age($sixth);
    $sink->fail = true;
    $cron->execute();
    $cron->execute();
    $check($enrollment($sixth)['status'] === 'unknown' && count($sink->messages) === 6, 'ambiguous delivery never retries');

    $seventh = $make('service-priority');
    $choose($seventh);
    $age($seventh);
    $queue->enroll($repo->get($id), $seventh[0], time());
    $db->insert($repo->native('kramkit_cart_handoff'), ['quote_id' => $seventh[0]]);
    $cron->execute();
    $check($enrollment($seventh)['status'] === 'requested_reminder' && count($sink->messages) === 6,
        'a one-time reminder claim takes priority over a campaign for the same quote');

    $sink->fail = false;
    $deferred = $make('late-activity');
    $choose($deferred);
    $age($deferred);
    $sink->afterRender = static fn () => $db->update($quotes, ['updated_at' => Repository::utc()],
        ['entity_id = ?' => $deferred[0]]);
    $cron->execute();
    $wait = $enrollment($deferred);
    $check($wait && $wait['status'] === 'pending' && (int)$wait['step'] === 0 && count($sink->messages) === 6,
        'activity during rendering defers an unsent step');
    $age($deferred);
    $queue->set((int)$wait['enrollment_id'], 'pending', ['due_at' => Repository::utc(time() - 1)]);
    $cron->execute();
    $check((int)$enrollment($deferred)['step'] === 1 && count($sink->messages) === 7, 'deferred step submitted once');

    $new = $make('historical');
    $choose($new);
    $db->update($campaigns, ['started_at' => Repository::utc(time() - 1800)], ['campaign_id = ?' => $id]);
    $age($new);
    $cron->execute();
    $check(!$enrollment($new), 'publishing does not backfill historic opt-ins or cart activity');

    $db->update($campaigns, ['started_at' => Repository::utc(time() - 9000)], ['campaign_id = ?' => $id]);
    $lateStock = $make('late-stock');
    $choose($lateStock);
    $age($lateStock);
    $queue->enroll($repo->get($id), $lateStock[0], time());
    $stockRow = $enrollment($lateStock);
    $sink->afterRender = static fn () => $setStock(0);
    $processor->process((int)$stockRow['enrollment_id']);
    $check($enrollment($lateStock)['status'] === 'stock' && count($sink->messages) === 7,
        'all products becoming unavailable after render records stock and blocks handoff');
    $setStock(30);

    $lateTitle = $make('late-title');
    $choose($lateTitle);
    $age($lateTitle);
    $queue->enroll($repo->get($id), $lateTitle[0], time());
    $titleRow = $enrollment($lateTitle);
    $revisedName = 'Revised canvas carryall';
    $sink->afterRender = static fn () => $productResource->saveAttribute($product->setName($revisedName), 'name');
    $processor->process((int)$titleRow['enrollment_id']);
    $check($enrollment($lateTitle)['status'] === 'pending' && count($sink->messages) === 7,
        'catalog content change after render defers handoff');
    $queue->set((int)$titleRow['enrollment_id'], 'pending', ['due_at' => Repository::utc(time() - 1)]);
    $processor->process((int)$titleRow['enrollment_id']);
    $check(count($sink->messages) === 8
        && str_contains(quoted_printable_decode($sink->messages[7]->getBodyText()), $revisedName),
        'deferred handoff renders the current catalog title');

    $scope->setValue(\KramKit\AbandonedCartRecovery\Model\Campaign\OneClick::CONFIG, '1',
        ScopeInterface::SCOPE_STORE, $storeId);
    $oneClick = $om->create(\KramKit\AbandonedCartRecovery\Model\Campaign\OneClick::class, ['scope' => $scope]);
    $splitMailer = $om->create(Mailer::class, compact('scope', 'builders', 'oneClick'));
    $splitProcessor = $om->create(Processor::class, ['mailer' => $splitMailer, 'logger' => new NullLogger()]);
    $publication = $om->create(Publication::class, ['mailer' => $splitMailer]);
    $draft = $om->get(Rules::class)->preset();
    $draft['quiet_start'] = $draft['quiet_end'] = '00:00';
    $draft['steps'][0]['template_b'] = 'kramkit_acr_campaign_followup';
    $draft['steps'][0]['delay_minutes'] = 30;
    $experiment = $campaignIds[] = $repo->save($storeId, 0, 0, 'Email variants', $draft);
    $publication->compare($storeId, $experiment, 1);
    $publication->test($storeId, $experiment, 1, 'seed@example.invalid');
    $check(count($sink->messages) === 10 && $sink->messages[8]->getSubject() !== $sink->messages[9]->getSubject()
        && !$sink->messages[9]->getSymfonyMessage()->getHeaders()->has('List-Unsubscribe'), 'both variants seeded safely');
    $repo->publish($storeId, $experiment, 1, $repo->get($experiment)['audience_summary']['key']);
    $db->update($campaigns, ['started_at' => Repository::utc(time() - 9000)], ['campaign_id = ?' => $experiment]);
    foreach (['A', 'B'] as $arm) {
        $index = 0;
        do {
            $name = 'variant-' . strtolower($arm) . ++$index;
            $recipient = $signatures->recipient($name . '@example.invalid');
        } while (\KramKit\AbandonedCartRecovery\Model\Campaign\TemplateTest::arm($recipient, $experiment, 1, 0) !== $arm);
        $fixture = $make($name);
        $choose($fixture);
        $age($fixture);
        $queue->enroll($repo->get($experiment), $fixture[0], time());
        $enrolled = $enrollment($fixture);
        $splitProcessor->process((int)$enrolled['enrollment_id']);
        $contact = $repo->row('delivery', 'enrollment_id', (int)$enrolled['enrollment_id']);
        $sent = end($sink->messages);
        $check($contact['variant'] === $arm && $sent->getSubject() === $sink->messages[$arm === 'A' ? 8 : 9]->getSubject(),
            'the assigned template is delivered');
        $headers = $sent->getSymfonyMessage()->getHeaders();
        $link = trim($headers->get('List-Unsubscribe')->getBodyAsString(), '<>');
        parse_str((string)parse_url($link, PHP_URL_QUERY), $params);
        $check($headers->get('List-Unsubscribe-Post')->getBodyAsString() === 'List-Unsubscribe=One-Click'
            && str_starts_with($link, 'https://') && str_contains($link, '/campaign/oneclick/')
            && $signatures->identify('oneclick', $storeId, $params['token']) === $recipient
            && $signatures->identify('oneclick', $storeId + 1, $params['token']) === null
            && !$permissions->unsubscribe($storeId, $params['token']), 'store-bound header and separate body authority');
        $guard->returned($storeId, $fixture[1] + 100, $contact['delivery_key']);
        if ($arm === 'B') {
            $guard->returned($storeId, $fixture[1], $contact['delivery_key']);
            $guard->returned($storeId, $fixture[1], $contact['delivery_key']);
        }
    }
    $activity = $om->get(\KramKit\AbandonedCartRecovery\ViewModel\Campaign\Admin::class)->activity($experiment);
    $check(count($activity) === 2 && $activity[0]['variant'] === 'A' && (int)$activity[0]['returns'] === 0
        && $activity[1]['variant'] === 'B' && (int)$activity[1]['returns'] === 1
        && count($sink->messages) === 12, 'verified returns separate arms and count link replay only once');

    echo "Passed $checks campaign checks. All mail stayed in the local sink.\n";
} finally {
    $db->delete($blocks);
    if ($orderIds) {
        $db->delete($orders, ['entity_id IN (?)' => $orderIds]);
    }
    if ($campaignIds) {
        $db->delete($assignments, ['campaign_id IN (?)' => $campaignIds]);
        $db->delete($designs, ['campaign_id IN (?)' => $campaignIds]);
        $db->delete($campaigns, ['campaign_id IN (?)' => $campaignIds]);
    }
    if ($ids) {
        $db->delete($quotes, ['entity_id IN (?)' => $ids]);
    }
    if ($accountIds) {
        $db->delete($customers, ['entity_id IN (?)' => $accountIds]);
    }
    if ($recipientKeys) {
        $db->delete($repo->table('recipient'), ['recipient_key IN (?)' => $recipientKeys]);
    }
    if ($sourceSaved) {
        $om->get(SourceItemsDeleteInterface::class)->execute([$source]);
    }
    if ($product->getId()) {
        $om->get(Registry::class)->register('isSecureArea', true, true);
        try {
            $productResource->delete($product);
        } finally {
            $om->get(Registry::class)->unregister('isSecureArea');
        }
    }
}
