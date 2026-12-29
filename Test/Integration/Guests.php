<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Api\RecoveryInterface;
use KramKit\AbandonedCartRecovery\Model\{Config, Mailer, Storage};
use KramKit\AbandonedCartRecovery\Model\Guest\{Rebuild, Records, Restore, Workflow};
use KramKit\AbandonedCartRecovery\Model\Headless\{Actions, RecoveryResult};
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Model\Indexer\Stock;
use Magento\Framework\App\{Area, Bootstrap, MutableScopeConfig, ResourceConnection, State};
use Magento\Framework\Exception\InputException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\Quote\Api\CartRepositoryInterfaceFactory;
use Magento\Quote\Model\{MaskedQuoteIdToQuoteIdInterface, QuoteIdToMaskedQuoteIdInterface};
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\{ScopeInterface, StoreManagerInterface};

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
$quotes = $resources->getTableName('quote');
$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$storeId = (int)$store->getId();
$om->get(StoreManagerInterface::class)->setCurrentStore($store);
$scope = $om->get(MutableScopeConfig::class);
foreach (['general/mode' => '2', 'guest/enabled' => '1', 'general/delay_minutes' => '60'] as $field => $value) {
    $scope->setValue('kramkit_cart_recovery/' . $field, $value, ScopeInterface::SCOPE_STORE, $storeId);
}
$config = new Config($scope);
$records = $om->create(Records::class, ['config' => $config]);
$restore = $om->create(Restore::class, ['records' => $records]);
$rebuild = $om->get(Rebuild::class);
require __DIR__ . '/Support/MailSink.php';
$mailer = $om->create(Mailer::class, ['config' => $config, 'builders' => $builders, 'scope' => $scope]);
$workflow = $om->create(Workflow::class, compact('config', 'records', 'mailer'));
$actions = $om->create(Actions::class, compact('config', 'records', 'workflow', 'restore'));
$checks = 0;
$check = static function (bool $value, string $what) use (&$checks): void {
    if (!$value) {
        throw new RuntimeException('Failed check ' . $what);
    }
    ++$checks;
};
$denied = static function (Closure $attempt, string $what) use ($check): void {
    try {
        $attempt();
    } catch (DomainException|InputException) {
        $check(true, $what);
        return;
    }
    $check(false, $what);
};
$blocks = $om->get(\KramKit\AbandonedCartRecovery\Model\Channel\Registry::class)->table('block');
foreach ([$quotes, $records->table('guest_block'), $records->table('limit'), $blocks] as $table) {
    if ($db->fetchOne($db->select()->from($table, 'COUNT(*)'))) {
        throw new RuntimeException('Use a fresh installation with empty carts, suppressions and rate limits.');
    }
}
$productResource = $om->get(ProductResource::class);
$products = $om->get(ProductRepositoryInterface::class);
$repository = $om->get(CartRepositoryInterfaceFactory::class);
$mask = static function (int $id) use ($om): string {
    $value = $om->get(QuoteIdToMaskedQuoteIdInterface::class)->execute($id);
    if ($value !== '') {
        return $value;
    }
    $record = $om->create(\Magento\Quote\Model\QuoteIdMask::class)->setQuoteId($id);
    $om->get(\Magento\Quote\Model\ResourceModel\Quote\QuoteIdMask::class)->save($record);
    return $record->getMaskedId();
};
$cart = static function (array $items, string $email = '') use ($storeId, $rebuild, $repository, $products): int {
    $quote = $rebuild->fresh($storeId);
    foreach ($items as $sku => $qty) {
        $product = $products->get($sku, false, $storeId, true);
        if (!$quote->addProduct($product, $qty) instanceof Item) {
            throw new RuntimeException('Failed to add fixture product.');
        }
    }
    if ($email) {
        $quote->setCustomerEmail($email)->setCustomerFirstname('García');
        $quote->getBillingAddress()->setStreet('Private Street')->setCity('Porto');
    }
    $repository->create()->save($quote);
    return (int)$quote->getId();
};
$token = static function (string $action) use ($sink): string {
    $message = end($sink->messages);
    $body = $message ? quoted_printable_decode($message->getBodyText()) : '';
    if (!preg_match('/#' . $action . '=([a-f0-9]{64})/', $body, $match)) {
        throw new RuntimeException('Expected a native email fragment for ' . $action);
    }
    return $match[1];
};
$age = static function (int $id) use ($db, $quotes, $records): void {
    $then = gmdate('Y-m-d H:i:s', time() - 7200);
    $db->update($quotes, ['updated_at' => $then], ['entity_id = ?' => $id]);
    $records->update($id, ['due_at' => $then, 'verified_at' => $then]);
};
$verified = static function (int $id, string $email) use ($workflow, $storeId, $token, $age): string {
    $workflow->request($id, $storeId, $email, '192.0.2.3', 60, true);
    $workflow->confirm($token('confirm'), $storeId);
    $age($id);
    $workflow->deliver($id);
    return $token('review');
};
$fixtures = [];
try {
    $first = 'portable-' . bin2hex(random_bytes(4));
    $second = 'seasonal-' . bin2hex(random_bytes(4));
    foreach ([$first, $second] as $sku) {
        $product = $om->create(Product::class);
        $product->setStoreId(0)->setWebsiteIds([(int)$store->getWebsiteId()])
            ->setAttributeSetId($product->getDefaultAttributeSetId())->setTypeId('simple')->setSku($sku)
            ->setName('Café 東京 ' . $sku)->setPrice(25)->setWeight(1)->setStatus(1)->setVisibility(4)->setTaxClassId(0)
            ->setStockData(['qty' => 25, 'is_in_stock' => 1, 'use_config_manage_stock' => 0, 'manage_stock' => 1]);
        $productResource->save($product);
        $fixtures[] = $product;
        $source = $om->get(SourceItemInterfaceFactory::class)->create();
        $source->setSourceCode($om->get(DefaultSourceProviderInterface::class)->getCode());
        $source->setSku($sku);
        $source->setQuantity(25);
        $source->setStatus(1);
        $om->get(SourceItemsSaveInterface::class)->execute([$source]);
        $om->get(Stock::class)->executeRow((int)$product->getId());
    }
    $email = 'one@example.invalid';
    $id = $cart([$first => 2, $second => 1], $email);
    $target = $cart([$first => 1]);
    $data = ['cartId' => $mask($id), 'email' => $email, 'minutes' => 60];
    $check($actions->run(0, ['operation' => 'guest_options'] + $data)['delay'] === 60, 'masked cart options');
    $denied(fn () => $actions->run(0, ['operation' => 'request'] + $data), 'explicit consent required');
    $denied(fn () => $actions->run(0, ['operation' => 'guest_options', 'cartId' => (string)$id]), 'no numeric IDs');
    $actions->run(0, ['operation' => 'request', 'consent' => true] + $data);
    $confirm = $token('confirm');
    $stop = $token('stop');
    $check($records->row($id)['address_cipher'] !== $email && count($sink->messages) === 1, 'encrypted verification');
    $denied(fn () => $workflow->confirm($confirm, $storeId + 1), 'cross-store confirmation');
    $workflow->confirm($confirm, $storeId);
    $denied(fn () => $workflow->confirm($confirm, $storeId), 'confirmation replay');
    $records->update($id, ['due_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
    $workflow->deliver($id);
    $check(count($sink->messages) === 1, 'fresh activity defers reminder');
    $age($id);
    $workflow->deliver($id);
    $workflow->deliver($id);
    $code = $token('review');
    $check(count($sink->messages) === 2 && !$records->row($id)['address_cipher'], 'exactly one reminder, address cleared');
    $check($token('stop') === $stop, 'first suppression link still valid');
    $denied(fn () => $restore->review($code, $storeId + 1, $target), 'cross-store return');
    $view = $restore->review($code, $storeId, $target);
    $check($view['choices'] === ['keep', 'merge', 'replace'] && $view['lines'][0]['price'] === 25.0,
        'choices with existing items and current MSI price');
    $db->update($quotes, ['customer_id' => 9999], ['entity_id = ?' => $target]);
    $denied(fn () => $restore->review($code, $storeId, $target), 'no signed-in destination');
    $db->update($quotes, ['customer_id' => null], ['entity_id = ?' => $target]);
    $db->update($quotes, ['reserved_order_id' => 'pending'], ['entity_id = ?' => $target]);
    $denied(fn () => $restore->review($code, $storeId, $target), 'no destination in checkout');
    $db->update($quotes, ['reserved_order_id' => null], ['entity_id = ?' => $target]);
    $check($restore->review($code, $storeId, $id)['choices'] === ['keep'], 'no duplicate on same device');
    $out = $om->get(ServiceOutputProcessor::class)->process(new RecoveryResult(['status' => 'review'] + $view),
        RecoveryInterface::class, 'execute');
    $check($out['lines'][0]['variant'] === $first && $out['choices'] === $view['choices'], 'REST output contract');
    $denied(fn () => $restore->apply($code, $storeId, 0, 'replace', $view['proof']), 'proof bound to destination');
    $product->setStatus(2);
    $productResource->save($product);
    $denied(fn () => $restore->apply($code, $storeId, $target, 'merge', $view['proof']), 'review changed stock again');
    $review = $actions->run(0, ['operation' => 'review', 'code' => $code, 'cartId' => $mask($target)]);
    $check($review['lines'][1]['state'] === 'unavailable', 'partial cart explicitly marked');
    $result = $actions->run(0, ['operation' => 'replace', 'code' => $code, 'proof' => $review['proof'],
        'cartId' => $mask($target)]);
    $newId = $om->get(MaskedQuoteIdToQuoteIdInterface::class)->execute($result['cart_id']);
    $new = $repository->create()->getActive($newId);
    $check(!in_array($newId, [$target, $id]) && (int)$new->getItemsQty() === 2 && !$new->getCustomerEmail()
        && !$new->getBillingAddress()->getCity() && !$new->getPayment()->getMethod(), 'fresh empty identity and payment');
    $check((int)$storage->cart($target)['items_qty'] === 1, 'prior cart untouched');
    $denied(fn () => $restore->review($code, $storeId, 0), 'return replay');
    $workflow->erase($stop, $storeId);
    $check(!$records->row($id) && $records->blocked($records->emailKey($email)), 'erase and suppress');
    $workflow->request($target, $storeId, $email, '192.0.2.1', 60, true);
    $check(count($sink->messages) === 2 && !$records->row($target), 'suppression honored on other carts');

    $other = $cart([$first => 2]);
    $code = $verified($other, 'merge@example.invalid');
    $view = $restore->review($code, $storeId, $target);
    $merged = $restore->apply($code, $storeId, $target, 'merge', $view['proof']);
    $check((int)$merged->getId() === $target && (int)$merged->getItemsQty() === 3, 'native quantity merge');
    $other = $cart([$first => 1]);
    $code = $verified($other, 'keep@example.invalid');
    $view = $restore->review($code, $storeId, $target);
    $check($restore->apply($code, $storeId, $target, 'keep', $view['proof']) === null
        && $records->row($other)['status'] === 'kept', 'keep consumes only the grant');
    $other = $cart([$first => 1]);
    $workflow->request($other, $storeId, 'expired@example.invalid', '192.0.2.2', 60, true);
    $records->update($other, ['expires_at' => gmdate('Y-m-d H:i:s', time() - 1)]);
    $denied(fn () => $workflow->confirm($token('confirm'), $storeId), 'expired verification');
    $workflow->cancel($other, $storeId);
    $check(!$records->row($other), 'cancel erases pending data');
    $other = $cart([$first => 1]);
    $workflow->request($other, $storeId, 'late@example.invalid', '192.0.2.2', 60, true);
    $workflow->confirm($token('confirm'), $storeId);
    $age($other);
    $prior = count($sink->messages);
    $sink->afterRender = static function () use ($db, $quotes, $other): void {
        $db->update($quotes, ['reserved_order_id' => 'late-checkout'], ['entity_id = ?' => $other]);
    };
    $workflow->deliver($other);
    $check(count($sink->messages) === $prior && $records->row($other)['status'] === 'closed',
        'a late checkout reservation stops a prepared message');

    $other = $cart([$first => 1]);
    $code = $verified($other, 'expired-return@example.invalid');
    $records->update($other, ['expires_at' => gmdate('Y-m-d H:i:s', time() - 1)]);
    $denied(fn () => $restore->review($code, $storeId, $target), 'expired return');
    $om->get(\KramKit\AbandonedCartRecovery\Cron\Guests::class)->execute();
    $check(!$records->row($other), 'expired return removed by cron');
    $other = $cart([$first => 1]);
    $code = $verified($other, 'masked-restore@example.invalid');
    $empty = $cart([]);
    $input = ['code' => $code, 'cartId' => $mask($empty)];
    $review = $actions->run(0, ['operation' => 'review'] + $input);
    $check(in_array('merge', $review['choices'], true), 'known empty mask can receive reviewed items');
    $actions->run(0, ['operation' => 'merge', 'proof' => $review['proof']] + $input);
    $check((int)$storage->cart($empty)['items_qty'] === 1, 'client can reload its original mask after response loss');
    $denied(fn () => $actions->run(0, ['operation' => 'merge', 'proof' => $review['proof']] + $input),
        'no duplicate after response loss');
    $other = $cart([$first => 1]);
    $prior = count($sink->messages);
    $gateway = $om->get(\KramKit\AbandonedCartRecovery\Model\Channel\Gateway::class);
    $sink->afterRender = static fn () => $gateway->blockEmail('blocked@example.invalid');
    $workflow->request($other, $storeId, 'blocked@example.invalid', '192.0.2.2', 60, true);
    $check(count($sink->messages) === $prior, 'late hard bounce blocks verification');
    for ($i = 1; $i <= 4; $i++) {
        $check($records->throttle('test', 'fixture', 3, 3600) === ($i <= 3), 'rate limit ' . $i);
    }
    echo "$checks guest and headless checks passed.\n";
} finally {
    $db->delete($blocks);
    $db->delete($quotes);
    $db->delete($records->table('guest_block'));
    $db->delete($records->table('limit'));
    $om->get(\Magento\Framework\Registry::class)->register('isSecureArea', true, true);
    foreach ($fixtures as $fixture) {
        $productResource->delete($fixture);
    }
}
