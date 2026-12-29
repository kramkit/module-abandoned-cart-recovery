<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Cron\GuestSeries as Worker;
use KramKit\AbandonedCartRecovery\Model\Campaign\{Permissions, Repository, Signatures};
use KramKit\AbandonedCartRecovery\Model\Config;
use KramKit\AbandonedCartRecovery\Model\Guest\Rebuild;
use KramKit\AbandonedCartRecovery\Model\GuestSeries\{Eligibility, Frequency, Mailer, Processor, Records, ReturnCart, ReturnRecords, Settings, Workflow};
use KramKit\AbandonedCartRecovery\Model\Storage;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Model\Indexer\Stock;
use Magento\Email\Model\ResourceModel\Template as EmailTemplateResource;
use Magento\Email\Model\{Template, TemplateFactory};
use Magento\Framework\App\{Area, Bootstrap, MutableScopeConfig, State};
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\Registry;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\{SourceItemsDeleteInterface, SourceItemsSaveInterface};
use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\Quote\Api\CartRepositoryInterfaceFactory;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\{ScopeInterface, StoreManagerInterface};

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run only on a disposable Magento store with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_CRONTAB));
$stores = $om->get(StoreManagerInterface::class);
$store = $stores->getDefaultStoreView();
$storeId = (int)$store->getId();
$stores->setCurrentStore($store);
$scope = $om->get(MutableScopeConfig::class);
$set = static function (string $field, string $value) use ($scope, $storeId): void {
    $scope->setValue('kramkit_cart_recovery/' . $field, $value, ScopeInterface::SCOPE_STORE, $storeId);
};
foreach ([
    'general/mode' => '2', 'guest/enabled' => '0', 'guest_series/enabled' => '0', 'guest_series/first_delay' => '15',
    'guest_series/second_delay' => '15', 'guest_series/third_delay' => '0', 'guest_series/fourth_delay' => '0',
    'guest_series/quiet_start' => '00:00', 'guest_series/quiet_end' => '00:00',
] as $field => $value) {
    $set($field, $value);
}
$scope->setValue('system/smtp/disable', '0', ScopeInterface::SCOPE_STORE, $storeId);
$scope->setValue(Settings::PREFIX . 'recipient_cap', '2');
$db = $om->get(Storage::class)->db();
$records = $om->get(Records::class);
$limits = $om->get(\KramKit\AbandonedCartRecovery\Model\Guest\Records::class)->table('limit');
foreach ([$limits, $records->table(), $records->table(Records::CONTACT)] as $table) {
    if ($db->fetchOne($db->select()->from($table, 'COUNT(*)'))) {
        throw new RuntimeException('Use an empty guest series store without rate limit history.');
    }
}
$campaign = $om->get(Repository::class);
$config = new Config($scope);
$settings = $om->create(Settings::class, ['scope' => $scope, 'config' => $config]);
$eligible = $om->create(Eligibility::class, ['settings' => $settings]);
$rebuild = $om->get(Rebuild::class);
$return = $om->create(ReturnCart::class, ['records' => $om->create(ReturnRecords::class, ['eligible' => $eligible])]);
$frequency = $om->create(Frequency::class, ['settings' => $settings]);
require __DIR__ . '/Support/MailSink.php';
$mailer = $om->create(Mailer::class, compact('builders', 'config'));
$workflow = $om->create(Workflow::class, compact('settings', 'eligible', 'mailer'));
$processor = $om->create(Processor::class, compact('settings', 'eligible', 'mailer', 'frequency'));
$worker = $om->create(Worker::class, compact('settings', 'processor', 'config'));
$permissions = $om->get(Permissions::class);
$signatures = $om->get(Signatures::class);

$checks = 0;
$check = static function (bool $value, string $what) use (&$checks): void {
    if (!$value) {
        throw new RuntimeException('Failed check ' . $what);
    }
    ++$checks;
};
$denied = static function (Closure $test, string $what) use ($check): void {
    try {
        $test();
    } catch (DomainException) {
        $check(true, $what);
        return;
    }
    $check(false, $what);
};
$body = static function () use ($sink): string {
    $message = end($sink->messages);
    return $message ? html_entity_decode(quoted_printable_decode($message->getBodyText()), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
};
$link = static function (string $pattern) use ($body): string {
    if (!preg_match($pattern, $body(), $match)) {
        throw new RuntimeException('Expected an action link in the native email.');
    }
    return $match[1];
};
$due = static function (int $id) use ($db, $campaign, $records): void {
    $past = Repository::utc(time() - 3600);
    $db->update($campaign->native('quote'), ['updated_at' => $past], ['entity_id = ?' => $id]);
    $records->update($id, ['due_at' => $past]);
};

$product = $om->create(Product::class);
$productResource = $om->get(ProductResource::class);
$sku = 'guest-series-' . bin2hex(random_bytes(6));
$product->setStoreId(0)->setWebsiteIds([(int)$store->getWebsiteId()])
    ->setAttributeSetId($product->getDefaultAttributeSetId())->setTypeId('simple')->setSku($sku)
    ->setName('Café 東京')->setUrlKey($sku)->setPrice(25)->setWeight(1)->setStatus(1)->setVisibility(4)->setTaxClassId(0)
    ->setStockData(['qty' => 25, 'is_in_stock' => 1, 'use_config_manage_stock' => 0, 'manage_stock' => 1]);
$cartIds = $recipients = [];
$sourceSaved = false;
$customTemplate = null;
try {
    $productResource->save($product);
    $source = $om->get(SourceItemInterfaceFactory::class)->create();
    $source->setSourceCode($om->get(DefaultSourceProviderInterface::class)->getCode());
    $source->setSku($sku);
    $source->setQuantity(25);
    $source->setStatus(1);
    $om->get(SourceItemsSaveInterface::class)->execute([$source]);
    $sourceSaved = true;
    $om->get(Stock::class)->executeRow((int)$product->getId());
    $newCart = static function () use ($storeId, $rebuild, $om, $product, &$cartIds): int {
        $quote = $rebuild->fresh($storeId);
        if (!$quote->addProduct($product, 2) instanceof Item) {
            throw new RuntimeException('Could not add guest marketing fixture item.');
        }
        $quote->setCustomerFirstname('García');
        $quote->getBillingAddress()->setStreet('Private Street')->setCity('Porto');
        $om->get(CartRepositoryInterfaceFactory::class)->create()->save($quote);
        return $cartIds[] = (int)$quote->getId();
    };
    $id = $newCart();
    $check($workflow->offer($id, $storeId) === null, 'disabled store displays no offer');
    $set('guest_series/enabled', '1');
    $check($workflow->offer($id, $storeId)['count'] === 2, 'separate guest marketing offer with two steps');
    $email = static function (string $local) use ($sku, $signatures, &$recipients): string {
        $address = $local . '+' . $sku . '@example.invalid';
        $recipients[] = $signatures->recipient($address);
        return $address;
    };
    $clientIp = '2001:db8::' . implode(':', str_split(bin2hex(random_bytes(8)), 4));
    $request = static function (int $quoteId, string $address, bool $agree = true) use ($workflow, $storeId, $clientIp): void {
        $offer = $workflow->offer($quoteId, $storeId);
        $workflow->request($quoteId, $storeId, $address, $clientIp, $offer['proof'], $agree);
    };
    $verify = static function (int $quoteId, string $address) use ($request, $workflow, $storeId, $link): void {
        $request($quoteId, $address);
        $workflow->confirm($link('/#confirm=([a-f0-9]{64})/'), $storeId);
    };

    $primary = $email('first');
    $denied(fn () => $request($id, $primary, false), 'explicit checkbox required');
    $request($id, $primary);
    $confirm = $link('/#confirm=([a-f0-9]{64})/');
    $check($records->row($id)['address_cipher'] !== $primary && !str_contains($body(), 'Café 東京')
        && !str_contains($body(), 'Private Street'), 'verification renders without cart or checkout details');
    $processor->deliver($id);
    $check(count($sink->messages) === 1, 'no marketing without inbox confirmation');
    $denied(fn () => $workflow->confirm($confirm, $storeId + 1), 'verification is store-bound');
    $workflow->confirm($confirm, $storeId);
    $denied(fn () => $workflow->confirm($confirm, $storeId), 'verification code is single use');
    $processor->deliver($id);
    $check(count($sink->messages) === 1, 'first inactivity delay enforced');
    $due($id);
    $processor->deliver($id);
    $processor->deliver($id);
    $code = $link('/#review=([a-f0-9]{64})/');
    $check(count($sink->messages) === 2 && str_contains($body(), 'Café 東京') && !str_contains($body(), 'Private Street')
        && (int)$records->row($id)['step'] === 1, 'first step renders products and advances once');
    $due($id);
    $processor->deliver($id);
    $processor->deliver($id);
    $check(count($sink->messages) === 3 && $link('/#review=([a-f0-9]{64})/') === $code
        && $records->row($id)['status'] === 'complete', 'second step uses same grant and completes once');
    $check($frequency->next(time(), $signatures->recipient($primary)) > time(), 'shared recipient cap counts guest contacts');
    $denied(fn () => $return->review($code, $storeId + 1, 0), 'return is store-bound');
    $review = $return->review($code, $storeId, 0);
    $restored = $return->apply($code, $storeId, 0, 'replace', $review['proof']);
    $cartIds[] = (int)$restored->getId();
    $check(!(int)$restored->getCustomerId() && !$restored->getCustomerEmail()
        && implode('', $restored->getBillingAddress()->getStreet()) === '', 'restoration omits customer and address data');
    $check(count($restored->getAllVisibleItems()) === 1 && !$records->row($id)['address_cipher'],
        'restoration preserves products and stops the series');
    $denied(fn () => $return->review($code, $storeId, 0), 'return grant is single use');

    $withdrawn = $newCart();
    $verify($withdrawn, $email('withdrawn'));
    $offer = $workflow->offer($withdrawn, $storeId);
    $workflow->withdraw($withdrawn, $storeId, $offer['proof']);
    $due($withdrawn);
    $processor->deliver($withdrawn);
    $check(count($sink->messages) === 4 && !$records->row($withdrawn)['address_cipher'], 'cart withdrawal prevents marketing');

    $blocked = $newCart();
    $verify($blocked, $email('blocked'));
    $stop = $link('/token=([a-f0-9]{128})/');
    $due($blocked);
    $sink->afterRender = static function () use ($permissions, $storeId, $stop, $check): void {
        $check($permissions->unsubscribe($storeId, $stop), 'permanent unsubscribe from actual email link');
    };
    $processor->deliver($blocked);
    $check(count($sink->messages) === 5 && !$records->row($blocked)['address_cipher'],
        'unsubscribe after rendering prevents transport handoff');
    $different = $newCart();
    $request($different, $email('blocked'));
    $check(count($sink->messages) === 5 && $records->row($different) === null, 'permanent unsubscribe blocks enrollment');

    $paused = $newCart();
    $verify($paused, $email('paused'));
    $set('guest_series/enabled', '0');
    $worker->execute();
    $check(count($sink->messages) === 6 && !$records->row($paused)['address_cipher'], 'pause closes contacts before due time');
    $set('guest_series/enabled', '1');
    $due($paused);
    $worker->execute();
    $check(count($sink->messages) === 6 && $records->row($paused)['status'] === 'closed', 'resume requires fresh consent');

    $capped = $newCart();
    $verify($capped, $primary);
    $due($capped);
    $processor->deliver($capped);
    $check(count($sink->messages) === 7 && $records->row($capped)['status'] === 'pending'
        && $records->row($capped)['due_at'] > Repository::utc(time() + 6 * 86400),
        'a new verified cart defers marketing when the address reaches the rolling cap');

    $staleSchedule = $newCart();
    $scope->setValue(Settings::PREFIX . 'recipient_cap', '4');
    $set('guest_series/fourth_delay', '15');
    $check($workflow->offer($staleSchedule, $storeId) === null, 'fourth step requires a third step');
    $set('guest_series/third_delay', '15');
    $set('guest_series/fourth_delay', '0');
    $check($workflow->offer($staleSchedule, $storeId)['count'] === 3, 'zero fourth delay leaves three steps');
    $request($staleSchedule, $email('stale-schedule'));
    $staleConfirm = $link('/#confirm=([a-f0-9]{64})/');
    $set('guest_series/fourth_delay', '15');
    $denied(fn () => $workflow->confirm($staleConfirm, $storeId), 'adding a fourth step invalidates prior consent');
    $check($records->row($staleSchedule)['status'] === 'closed', 'the changed schedule closes the old enrollment');

    $set('guest_series/third_template', '2147483647');
    $check($settings->get($storeId) === null, 'a missing saved email template prevents an offer');
    $templateResource = $om->get(EmailTemplateResource::class);
    $customTemplate = $om->get(TemplateFactory::class)->create();
    $customTemplate->setData([
        'template_code' => $sku,
        'template_subject' => 'Your third guest cart follow-up',
        'template_type' => Template::TYPE_HTML,
        'orig_template_code' => 'kramkit_acr_series_followup',
        'template_text' => '<p><a href="{{var open_url|escape}}">Review your cart</a></p>'
            . '<p><a href="{{var unsubscribe_url|escape}}">Unsubscribe</a></p>',
    ]);
    $templateResource->save($customTemplate);
    $choices = $om->get(\KramKit\AbandonedCartRecovery\Model\GuestSeries\Templates::class)->toOptionArray();
    $check(in_array((string)$customTemplate->getId(), array_column($choices, 'value'), true),
        'saved guest marketing template appears among the merchant choices');
    $set('guest_series/third_template', (string)$customTemplate->getId());
    $set('guest_series/fourth_template', 'kramkit_acr_series_first');

    $staleTemplate = $newCart();
    $verify($staleTemplate, $email('stale-template'));
    $customSubject = 'Another look at your guest cart';
    $customTemplate->setTemplateSubject($customSubject);
    $templateResource->save($customTemplate);
    $before = count($sink->messages);
    $due($staleTemplate);
    $processor->deliver($staleTemplate);
    $check(count($sink->messages) === $before && $records->row($staleTemplate)['status'] === 'closed',
        'editing a saved email template after opt-in closes the series before handoff');

    $four = $newCart();
    $fourAddress = $email('four-steps');
    $fourRecipient = $signatures->recipient($fourAddress);
    $check($workflow->offer($four, $storeId)['count'] === 4, 'the offer discloses four scheduled emails');
    $verify($four, $fourAddress);
    $before = count($sink->messages);
    $firstSubject = $sink->messages[1]->getSubject();
    $followupSubject = $sink->messages[2]->getSubject();
    $check($firstSubject !== $followupSubject, 'the built-in marketing subjects are distinct');
    foreach ([$firstSubject, $followupSubject, $customSubject, $firstSubject] as $step => $expectedSubject) {
        $due($four);
        $processor->deliver($four);
        $processor->deliver($four);
        $check(count($sink->messages) === $before + $step + 1
            && $sink->messages[$before + $step]->getSubject() === $expectedSubject,
            'native delivery renders the selected subject exactly once for step ' . ($step + 1));
    }
    $claims = $db->fetchCol($db->select()->from($records->table(Records::CONTACT), 'step')
        ->where('quote_id = ?', $four)->order('step'));
    $check(array_map('intval', $claims) === [0, 1, 2, 3] && $records->row($four)['status'] === 'complete',
        'four unique contacts complete the series');
    $now = time();
    $check($frequency->next($now, $fourRecipient) > $now + 6 * 86400, 'all four contacts count toward the rolling cap');

    // Expire the completed enrollment while retaining its recent claims to exercise the cap across carts.
    $records->update($four, ['expires_at' => Repository::utc(time() - 1)]);
    $fifth = $newCart();
    $verify($fifth, $fourAddress);
    $before = count($sink->messages);
    $due($fifth);
    $processor->deliver($fifth);
    $check(count($sink->messages) === $before && $records->row($fifth)['status'] === 'pending'
        && $records->row($fifth)['due_at'] > Repository::utc(time() + 6 * 86400),
        'the rolling cap defers a fifth contact on a newly verified cart');
} finally {
    if ($customTemplate && $customTemplate->getId()) {
        $registry = $om->get(Registry::class);
        $registry->register('isSecureArea', true, true);
        try {
            $templateResource->delete($customTemplate);
        } finally {
            $registry->unregister('isSecureArea');
        }
    }
    $db->delete($limits);
    if ($cartIds) {
        $db->delete($records->table(Records::CONTACT), ['quote_id IN (?)' => $cartIds]);
        $db->delete($campaign->native('quote'), ['entity_id IN (?)' => $cartIds]);
    }
    if ($recipients) {
        $db->delete($campaign->table('recipient'), ['recipient_key IN (?)' => array_unique($recipients)]);
    }
    if ($sourceSaved) {
        $om->get(SourceItemsDeleteInterface::class)->execute([$source]);
    }
    if ($product->getId()) {
        $registry = $om->get(Registry::class);
        $registry->register('isSecureArea', true, true);
        try {
            $productResource->delete($product);
        } finally {
            $registry->unregister('isSecureArea');
        }
    }
}
echo 'Guest series checks passed (' . $checks . ").\n";
