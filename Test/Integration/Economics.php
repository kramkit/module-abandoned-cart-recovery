<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Model\Campaign\{Permissions, Repository};
use KramKit\AbandonedCartRecovery\Model\Economics\{Incentives, Ledger, Offers, Report, Settings};
use KramKit\AbandonedCartRecovery\Plugin\Economics\SalesRuleGuard;
use Magento\Catalog\Model\ProductFactory;
use Magento\Framework\App\{Area, Bootstrap, MutableScopeConfig, State};
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Quote\Model\Quote\ItemFactory as QuoteItemFactory;
use Magento\Quote\Model\QuoteFactory;
use Magento\Sales\Model\Order\ItemFactory as OrderItemFactory;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Service\OrderService;
use Magento\SalesRule\Model\CouponFactory;
use Magento\SalesRule\Model\ResourceModel\Coupon\UsageFactory;
use Magento\SalesRule\Model\Rule\CustomerFactory;
use Magento\SalesRule\Model\ResourceModel\Rule as RuleResource;
use Magento\SalesRule\Model\{Rule, RuleFactory, Utility, ValidateCoupon};
use Magento\Store\Model\{ScopeInterface, StoreManagerInterface};

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run only on a disposable Magento store with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_FRONTEND));
$repo = $om->get(Repository::class);
$db = $repo->db();
$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$storeId = (int)$store->getId();
$storeManager = $om->get(StoreManagerInterface::class);
$storeManager->setCurrentStore($storeId);
$currency = $store->getBaseCurrencyCode();
$scope = $om->get(MutableScopeConfig::class);
$set = static fn (string $name, string $value) => $scope->setValue(
    'kramkit_cart_recovery/economics/' . $name, $value, ScopeInterface::SCOPE_STORE, $storeId
);
foreach (['budget' => '10', 'margin' => '20', 'expiry_hours' => '48', 'minimum_improvement' => '5'] as $name => $value) {
    $set($name, $value);
}
$settings = new Settings($scope);
$ledger = $om->create(Ledger::class, ['settings' => $settings]);
$incentives = $om->create(Incentives::class, ['settings' => $settings, 'ledger' => $ledger]);
$report = $om->create(Report::class, ['settings' => $settings]);
$permissions = $om->get(Permissions::class);

$tables = [];
foreach (['customer_entity', 'quote', 'quote_item', 'sales_order', 'sales_order_item', 'sales_creditmemo',
    'sales_creditmemo_item', 'salesrule', 'kramkit_acr_campaign', 'kramkit_acr_recipient', Ledger::ASSIGNMENT,
    Ledger::DESIGN, Offers::OFFER, Offers::BUDGET] as $name) {
    $tables[$name] = $repo->native($name);
    if ($db->fetchOne($db->select()->from($tables[$name], 'COUNT(*)'))) {
        throw new RuntimeException('Use a fresh installation without existing customers, orders, rules or campaign data.');
    }
}
$insert = static function (string $name, array $row) use ($tables, $db): int {
    $db->insert($tables[$name], $row);
    return (int)$db->lastInsertId($tables[$name]);
};
$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$rejects = static function (callable $operation, string $label) use ($check): void {
    try {
        $operation();
    } catch (LocalizedException) {
        $check(true, $label);
        return;
    }
    $check(false, $label);
};
$now = gmdate('Y-m-d H:i:s');
$past = gmdate('Y-m-d H:i:s', time() - 3600);
$rule = $om->get(RuleFactory::class)->create();
$ruleResource = $om->get(RuleResource::class);
$campaignId = 0;
$customers = $quotes = $orders = $recipientKeys = [];
try {
    $rule->setName('Synthetic fixed recovery offer')->setIsActive(1)->setWebsiteIds([(int)$store->getWebsiteId()])
        ->setCustomerGroupIds([1])->setCouponType(Rule::COUPON_TYPE_SPECIFIC)->setUseAutoGeneration(1)
        ->setSimpleAction(Rule::CART_FIXED_ACTION)->setDiscountAmount(10)->setStopRulesProcessing(1);
    $ruleResource->save($rule);
    $ruleId = (int)$rule->getId();
    $rule = $om->get(RuleFactory::class)->create();
    $ruleResource->load($rule, $ruleId);
    $definition = json_encode(['holdout_percent' => 50, 'window_days' => 14, 'steps' => [
        ['rule_id' => 0], ['rule_id' => $ruleId, 'delay_minutes' => 30]
    ]], JSON_THROW_ON_ERROR);
    $campaignId = $insert('kramkit_acr_campaign', [
        'store_id' => $storeId, 'revision' => 1, 'name' => 'Synthetic economics campaign', 'state' => 'published',
        'draft' => $definition, 'published' => $definition, 'started_at' => $past
    ]);

    $groups = ['control' => [], 'offer' => [], 'no_offer' => []];
    for ($number = 1; $number <= 64; ++$number) {
        $email = 'economics-' . $number . '@example.invalid';
        $customer = $customers[] = $insert('customer_entity', [
            'website_id' => (int)$store->getWebsiteId(), 'store_id' => $storeId, 'group_id' => 1,
            'email' => $email, 'firstname' => 'Amélie', 'lastname' => 'García'
        ]);
        $quote = $quotes[] = $insert('quote', [
            'store_id' => $storeId, 'customer_id' => $customer, 'customer_group_id' => 1, 'customer_email' => $email,
            'is_active' => 1, 'items_count' => 1, 'items_qty' => 1, 'base_currency_code' => $currency,
            'quote_currency_code' => $currency,
        ]);
        $insert('quote_item', [
            'quote_id' => $quote, 'store_id' => $storeId, 'name' => 'Synthetic product', 'qty' => 1,
            'product_type' => 'simple', 'base_cost' => 40, 'base_row_total' => 100
        ]);
        if ($number === 1) {
            $check($ledger->assign($storeId, $campaignId, 1, $customer, $quote, 50, 14) === 'excluded',
                'assignment requires separate marketing permission');
        }
        $form = $permissions->form($quote, $customer, $storeId);
        $permissions->change($quote, $customer, $storeId, 'allow', $form['signature']);
        $consent = $permissions->current($storeId, $customer);
        $recipientKeys[] = $consent['recipient_key'];
        $arm = $ledger->assign($storeId, $campaignId, 1, $customer, $quote, 50, 14);
        $check($arm !== 'excluded' && $ledger->assign($storeId, $campaignId, 1, $customer, $quote, 50, 14) === $arm,
            'recipient assignment persists');
        $assignment = $ledger->find(['store_id' => $storeId, 'campaign_id' => $campaignId,
            'revision' => 1, 'customer_id' => $customer]);
        $db->insert($repo->table('enrollment'), [
            'store_id' => $storeId, 'campaign_id' => $campaignId, 'revision' => 1, 'customer_id' => $customer,
            'quote_id' => $quote, 'step' => 1, 'status' => $arm === 'control' ? 'control' : 'pending', 'currency' => $currency,
            'due_at' => $past, 'enrolled_at' => $past, 'updated_at' => $past, 'consent_revision' => $consent['revision'],
            'recipient_key' => $consent['recipient_key']
        ]);
        $groups[$assignment['offer_arm'] ?? $arm][] = [$customer, $quote];
        if (count($groups['offer']) >= 2 && $groups['control'] && $groups['no_offer']) {
            break;
        }
    }
    $check(count($groups['offer']) >= 2 && $groups['control'] && $groups['no_offer'], 'nonempty randomized arms');
    [$customer, $quote] = $groups['offer'][0];
    [$otherCustomer, $otherQuote] = $groups['offer'][1];
    [$heldCustomer, $heldQuote] = $groups['control'][0];
    [$plainCustomer, $plainQuote] = $groups['no_offer'][0];
    $check($incentives->issue($storeId, $campaignId, 1, $customer, $quote, $ruleId) === null,
        'no coupon before the first submission');
    foreach ([$groups['offer'][0], $groups['offer'][1], $groups['control'][0], $groups['no_offer'][0]] as [$owner, $cart]) {
        $ledger->submitted($storeId, $campaignId, 1, $owner, $cart, 1.25);
    }
    $check($incentives->issue($storeId, $campaignId, 1, $heldCustomer, $heldQuote, $ruleId) === null
        && $incentives->issue($storeId, $campaignId, 1, $plainCustomer, $plainQuote, $ruleId) === null,
        'offer assignment is required');
    $issue = static fn (int $owner, int $cart) => $incentives->issue($storeId, $campaignId, 1, $owner, $cart, $ruleId);
    $code = $issue($customer, $quote);
    $check(is_string($code) && str_starts_with($code, Offers::PREFIX) && $issue($customer, $quote) === $code
        && $issue($otherCustomer, $otherQuote) === null, 'single reserved code within configured budget');
    $first = $incentives->resolve($code);
    $db->update($tables[Offers::OFFER], ['expires_at' => $past], ['offer_id = ?' => $first['offer_id']]);
    $code = $issue($otherCustomer, $otherQuote);
    $check(is_string($code) && $incentives->resolve($code)['status'] === 'reserved',
        'unused expiration releases the reservation');
    $ledger->returned($storeId, $campaignId, 1, $otherCustomer, $otherQuote);
    $ledger->returned($storeId, $campaignId, 1, $heldCustomer, $heldQuote);

    $nativeQuote = $om->get(QuoteFactory::class)->create()->setStoreId($storeId)->setCustomerId($otherCustomer)
        ->setCustomerGroupId(1)->setBaseCurrencyCode($currency)->setCouponCode($code);
    $product = $om->get(ProductFactory::class)->create()->setTypeId('simple')->setStatus(1);
    $nativeQuote->addItem($om->get(QuoteItemFactory::class)->create()->setStoreId($storeId)->setProductType('simple')
        ->setData('product', $product)->setQty(1)->setBaseRowTotal(100)->setBaseCost(40));
    $address = $nativeQuote->getBillingAddress();
    $nativeUtility = new Utility(
        $om->get(UsageFactory::class),
        $om->get(CouponFactory::class),
        $om->get(CustomerFactory::class),
        $om->get(DataObjectFactory::class),
        $om->get(PriceCurrencyInterface::class),
        $om->get(ValidateCoupon::class)
    );
    $guard = $om->create(SalesRuleGuard::class, ['incentives' => $incentives]);
    $canApply = static fn () => $guard->aroundCanProcessRule($nativeUtility, $nativeUtility->canProcessRule(...), $rule, $address);
    $check($canApply(), 'native coupon rule accepts intended recipient');
    $nativeQuote->setCustomerId($customer);
    $check(!$canApply() && !$om->get(Utility::class)->canProcessRule($rule, $address),
        'native coupon rule and plugin wiring reject wrong recipient');
    $nativeQuote->setCustomerId($otherCustomer)->setIsMultiShipping(true);
    $check(!$canApply(), 'native coupon rule rejects multiple shipping addresses');

    $order = $om->get(OrderFactory::class)->create()->setStoreId($storeId)->setQuoteId($otherQuote)
        ->setCustomerId($otherCustomer)->setCustomerGroupId(1)->setBaseCurrencyCode($currency)
        ->setBaseDiscountAmount(-10)->setCouponCode($code)->setAppliedRuleIds((string)$ruleId);
    $orderLine = $om->get(OrderItemFactory::class)->create()->setProductId(999999)->setProductType('simple')->setBaseCost(40)
        ->setQtyOrdered(1)->setBaseRowTotal(100)->setBaseDiscountAmount(10)->setAppliedRuleIds((string)$ruleId);
    $order->setItems([$orderLine]);
    $orderLine->setAppliedRuleIds($ruleId . ',999999');
    $rejects(fn () => $incentives->claim($order), 'stacked order discount rejected before payment');
    $check($incentives->resolve('KKR-SUMMER') === null, 'merchant codes with a similar prefix stay independent');
    $order->setCouponCode(Offers::PREFIX . str_repeat('0', 32));
    $rejects(fn () => $om->get(OrderService::class)->place($order), 'native placement plugin rejects an unknown recovery code');
    $order->setCouponCode($code);
    $orderLine->setAppliedRuleIds((string)$ruleId)->setBaseCost(95);
    $rejects(fn () => $incentives->claim($order), 'order with insufficient margin rejected');
    $orderLine->setBaseCost(40);
    if (getenv('REMINDER_ORDER_TEST') === 'offline') {
        require __DIR__ . '/Support/OfflineOrder.php';
    } else {
        $incentives->claim($order);
    }
    $rejects(fn () => $incentives->claim($order), 'second order rejected after claim');

    $orderId = $orders[] = $insert('sales_order', [
        'store_id' => $storeId, 'quote_id' => $otherQuote, 'customer_id' => $otherCustomer, 'state' => 'processing',
        'order_currency_code' => $currency, 'base_currency_code' => $currency, 'coupon_code' => $code
    ]);
    $line = $insert('sales_order_item', [
        'order_id' => $orderId, 'store_id' => $storeId, 'qty_ordered' => 2, 'product_type' => 'simple',
        'row_total' => 100, 'base_cost' => 20, 'discount_amount' => 10
    ]);
    $memo = $insert('sales_creditmemo', ['order_id' => $orderId, 'store_id' => $storeId, 'state' => 2]);
    $insert('sales_creditmemo_item', ['parent_id' => $memo, 'order_item_id' => $line, 'qty' => 1,
        'row_total' => 50, 'discount_amount' => 5]);
    $orders[] = $insert('sales_order', [
        'store_id' => $storeId, 'customer_id' => $heldCustomer, 'state' => 'canceled', 'order_currency_code' => $currency
    ]);
    $result = $report->read($storeId, $campaignId, 1)[$currency];
    $control = $result['arms']['control'];
    $treatment = $result['arms']['treatment'];
    $check($control['assigned'] > 0 && $control['orders'] === 0
        && $control['submitted'] === 0 && $control['verified_returns'] === 0, 'zero-order holdouts and no contact');
    $check($treatment['orders'] === 1 && $treatment['orders_after_contact'] === 1
        && $treatment['verified_returns'] === 1 && $treatment['orders_after_return'] === 1
        && $treatment['orders_with_coupon'] === 1, 'separate verified return and post-contact order metrics');
    $check($treatment['revenue'] === 45.0 && $treatment['cost'] === 20.0
        && $treatment['discount'] === 5.0 && $treatment['covered_lines'] === 1, 'native refund-adjusted economics');
    $check($result['contact_effect']['state'] === 'sample' && $result['incentive_effect']['state'] === 'sample',
        'immature sample is insufficient');
} finally {
    foreach ([['sales_order', 'entity_id', $orders], [Offers::OFFER, 'store_id', [$storeId]],
        [Offers::BUDGET, 'store_id', [$storeId]], [Ledger::ASSIGNMENT, 'store_id', [$storeId]],
        [Ledger::DESIGN, 'store_id', [$storeId]], ['kramkit_acr_campaign', 'campaign_id', [$campaignId]],
        ['quote', 'entity_id', $quotes], ['customer_entity', 'entity_id', $customers],
        ['kramkit_acr_recipient', 'recipient_key', $recipientKeys]] as [$table, $key, $ids]) {
        if ($ids) {
            $db->delete($tables[$table], [$key . ' IN (?)' => $ids]);
        }
    }
    if ($rule->getId()) {
        $ruleResource->delete($rule);
    }
}
echo 'Passed ' . $checks . " recovery economics checks.\n";
