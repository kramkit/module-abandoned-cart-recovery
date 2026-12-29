<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Model\Economics\Settings;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Model\Indexer\Stock;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\{QuoteFactory, QuoteManagement};
use Magento\Store\Model\ScopeInterface;

// Included by Economics.php after the recipient and campaign have been created on an empty store.
if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable' || getenv('REMINDER_ORDER_TEST') !== 'offline'
    || !isset($om, $code, $otherCustomer) || $om->get(Settings::class)->budgetCents($storeId) !== 1000
    || $om->get(ScopeConfigInterface::class)->isSetFlag('sales_email/order/enabled', ScopeInterface::SCOPE_STORE, $storeId)
) {
    throw new RuntimeException('The offline fixture requires a disposable store, a budget of 10 and disabled order email.');
}
$sku = 'fixture-' . bin2hex(random_bytes(8));
$productResource = $om->get(ProductResource::class);
$fixture = $om->create(Product::class);
$cart = $om->get(QuoteFactory::class)->create()->setStore($store)->setIsActive(true);
$repository = $om->get(CartRepositoryInterface::class);
try {
    $fixture->setStoreId(0)->setWebsiteIds([(int)$store->getWebsiteId()])
        ->setAttributeSetId($fixture->getDefaultAttributeSetId())->setTypeId('virtual')->setSku($sku)
        ->setName('Studio session')->setPrice(100)->setCost(40)->setStatus(1)->setVisibility(4)->setTaxClassId(0)
        ->setStockData(['qty' => 10, 'is_in_stock' => 1, 'use_config_manage_stock' => 0, 'manage_stock' => 1]);
    $productResource->save($fixture);
    $source = $om->get(SourceItemInterfaceFactory::class)->create();
    $source->setSourceCode($om->get(DefaultSourceProviderInterface::class)->getCode());
    $source->setSku($sku);
    $source->setQuantity(10);
    $source->setStatus(1);
    $om->get(SourceItemsSaveInterface::class)->execute([$source]);
    $om->get(Stock::class)->executeRow((int)$fixture->getId());
    $buyer = $om->get(CustomerRepositoryInterface::class)->getById($otherCustomer);
    $cart->assignCustomer($buyer)->setCustomerIsGuest(false);
    $added = $cart->addProduct($om->get(ProductRepositoryInterface::class)->get($sku, false, $storeId, true), 1);
    $check($added instanceof \Magento\Quote\Model\Quote\Item, 'virtual product in a native quote');
    $cart->getBillingAddress()->addData([
        'firstname' => 'Emma', 'lastname' => 'Silva', 'street' => ['101 Example Street'],
        'city' => 'San Francisco', 'postcode' => '94105', 'region' => 'California', 'region_id' => 12,
        'country_id' => 'US', 'telephone' => '4155550194', 'email' => $buyer->getEmail()
    ]);
    $cart->getPayment()->setQuote($cart)->importData(['method' => 'checkmo']);
    $repository->save($cart->setTotalsCollectedFlag(false));
    $cart->setCouponCode($code)->setTotalsCollectedFlag(false)->collectTotals();
    $repository->save($cart);
    $check($cart->getCouponCode() === $code && (float)$cart->getBaseGrandTotal() === 90.0,
        'native totals apply the intended discount');
    $check($cart->getPayment()->getMethod() === 'checkmo', 'offline payment only');
    $placed = $om->get(QuoteManagement::class)->submit($cart);
    $check($placed && $placed->getId() && (float)$placed->getBaseGrandTotal() === 90.0
        && $placed->getCouponCode() === $code && $incentives->resolve($code)['status'] === 'claimed',
        'Magento order placed with one claimed coupon');
} finally {
    if ($cart->getId()) {
        $placedIds = $db->fetchCol($db->select()->from($tables['sales_order'], 'entity_id')
            ->where('quote_id = ?', $cart->getId()));
        if ($placedIds) {
            $db->delete($repo->native('sales_order_grid'), ['entity_id IN (?)' => $placedIds]);
            $db->delete($tables['sales_order'], ['entity_id IN (?)' => $placedIds]);
        }
        $db->delete($tables['quote'], ['entity_id = ?' => $cart->getId()]);
    }
    $db->delete($repo->native('inventory_reservation'), ['sku = ?' => $sku]);
    if ($fixture->getId()) {
        $om->get(\Magento\Framework\Registry::class)->register('isSecureArea', true, true);
        $productResource->delete($fixture);
    }
}
