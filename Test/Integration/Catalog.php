<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Model\Catalog\{Cart, Display, EmailSummary, Recommendations};
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Link;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\Link as LinkResource;
use Magento\CatalogInventory\Model\Indexer\Stock;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable;
use Magento\Framework\App\{Area, Bootstrap, MutableScopeConfig, ResourceConnection, State};
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\Registry;
use Magento\Framework\UrlInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\{SourceItemsDeleteInterface, SourceItemsSaveInterface};
use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\InventoryReservationsApi\Model\{AppendReservationsInterface, ReservationBuilderInterface};
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\{ScopeInterface, StoreManagerInterface};
use Magento\Store\Model\App\Emulation;

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run only on a disposable Magento store with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_CRONTAB));
$stores = $om->get(StoreManagerInterface::class);
$store = $stores->getDefaultStoreView();
$stores->setCurrentStore($store);
$storeId = (int)$store->getId();
$dbResource = $om->get(ResourceConnection::class);
$db = $dbResource->getConnection();
$table = $dbResource->getTableName(...);
$scope = $om->get(MutableScopeConfig::class);
$scope->setValue('general/locale/code', 'fr_FR', ScopeInterface::SCOPE_STORE, $storeId);
$scope->setValue(Cart::SKIP_ANY_UNAVAILABLE, '0', ScopeInterface::SCOPE_STORE, $storeId);
$catalog = $om->create(Cart::class, ['scope' => $scope, 'display' => $om->create(Display::class, ['scope' => $scope])]);
$resource = $om->get(ProductResource::class);
$suffix = bin2hex(random_bytes(5));
$sourceCode = $om->get(DefaultSourceProviderInterface::class)->getCode();
$products = $sources = $carts = [];
$customerId = 0;
$checks = 0;

$check = static function (bool $pass, string $description) use (&$checks): void {
    if (!$pass) {
        throw new RuntimeException('Failed check: ' . $description);
    }
    ++$checks;
};
$product = static function (string $key, string $name, float $qty, string $type = 'simple', int $visibility = 4) use (
    $om, $store, $resource, $suffix, $sourceCode, &$products, &$sources
): Product {
    $sku = 'catalog-' . $suffix . '-' . $key;
    $fixture = $om->create(Product::class);
    $fixture->setStoreId(0)->setWebsiteIds([(int)$store->getWebsiteId()])
        ->setAttributeSetId($fixture->getDefaultAttributeSetId())->setTypeId($type)->setSku($sku)->setUrlKey($sku)
        ->setName($name)->setPrice(12.75)->setWeight(1)->setStatus(1)->setVisibility($visibility)->setTaxClassId(0)
        ->setStockData(['qty' => $qty, 'is_in_stock' => 1, 'use_config_manage_stock' => 0, 'manage_stock' => 1,
            'use_config_backorders' => 0, 'backorders' => 0]);
    $resource->save($fixture);
    $products[] = $fixture;
    if ($type === 'simple') {
        $source = $om->get(SourceItemInterfaceFactory::class)->create();
        $source->setSourceCode($sourceCode);
        $source->setSku($sku);
        $source->setQuantity($qty);
        $source->setStatus($qty > 0 ? 1 : 0);
        $om->get(SourceItemsSaveInterface::class)->execute([$source]);
        $sources[] = $source;
    }
    $om->get(Stock::class)->executeRow((int)$fixture->getId());
    return $fixture;
};
$cart = static function (int $count, bool $guest = false) use ($db, $table, $storeId, &$customerId, &$carts): int {
    $db->insert($table('quote'), ['store_id' => $storeId, 'customer_id' => $guest ? null : $customerId,
        'is_active' => 1, 'customer_email' => 'private-address@example.invalid', 'customer_is_guest' => 0,
        'quote_currency_code' => 'JPY', 'items_count' => $count, 'items_qty' => $count]);
    return $carts[] = (int)$db->lastInsertId($table('quote'));
};
$item = static function (int $quote, Product $fixture, int $qty, ?int $parent = null) use ($db, $table, $storeId): int {
    $db->insert($table('quote_item'), ['quote_id' => $quote, 'store_id' => $storeId, 'parent_item_id' => $parent,
        'product_id' => (int)$fixture->getId(), 'product_type' => $fixture->getTypeId(), 'qty' => $qty,
        'price' => 9981, 'sku' => 'private-engraving-sku', 'name' => 'Private engraving on saved item']);
    return (int)$db->lastInsertId($table('quote_item'));
};

try {
    $db->insert($table('customer_entity'), ['website_id' => (int)$store->getWebsiteId(), 'store_id' => $storeId,
        'email' => 'catalog-' . $suffix . '@example.invalid', 'firstname' => 'Renée', 'lastname' => 'Tanaka']);
    $customerId = (int)$db->lastInsertId($table('customer_entity'));
    $main = $product('main', 'Café <b>東京</b>', 30);
    $second = $product('second', 'Travel pouch', 3);
    $quote = $cart(3);
    $firstItem = $item($quote, $main, 2);
    $item($quote, $second, 2);
    $item($quote, $second, 2);
    $db->insert($table('quote_item_option'), ['item_id' => $firstItem, 'product_id' => (int)$main->getId(),
        'code' => 'info_buyRequest', 'value' => '{"engraving":"Private Monogram Name"}']);

    $summary = $catalog->summary($quote, $storeId);
    $check($summary['allowed'] && count($summary['items']) === 1 && $summary['items'][0]['qty'] === '2',
        'the valid line remains when aggregate demand for another SKU exceeds stock');
    $check($summary['items'][0]['name'] === $main->getName() && $summary['items'][0]['price'] !== ''
        && str_contains($summary['items'][0]['price'], '12,75'), 'current catalog title and localized store-currency price');
    $check($summary['revision'] === $catalog->summary($quote, $storeId)['revision'], 'stable content revision');
    $emulation = $om->get(Emulation::class);
    $emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
    try {
        $html = $om->get(EmailSummary::class)->html($summary);
    } finally {
        $emulation->stopEnvironmentEmulation();
    }
    $check(str_contains($html, '&lt;b&gt;東京&lt;/b&gt;') && !str_contains($html, 'Private')
        && !str_contains($html, 'private-') && !str_contains($html, '9981'), 'escaped catalog text without saved cart data');
    $check(!$catalog->summary($quote, $storeId + 1000)['items'], 'wrong store cannot produce a summary');

    $scope->setValue(Cart::SKIP_ANY_UNAVAILABLE, '1', ScopeInterface::SCOPE_STORE, $storeId);
    $check(!$catalog->allows($quote, $storeId), 'store policy suppresses a mixed-availability cart');
    $scope->setValue(Cart::SKIP_ANY_UNAVAILABLE, '0', ScopeInterface::SCOPE_STORE, $storeId);

    $guest = $cart(1, true);
    $item($guest, $main, 1);
    $check(!$catalog->summary($guest, $storeId)['items'] && $catalog->allows($guest, $storeId, true)
        && $catalog->summary($guest, $storeId, true)['items'][0]['name'] === $main->getName()
        && !$catalog->summary($quote, $storeId, true)['items'], 'guest and account paths use distinct cart scopes');
    $missing = $cart(1);
    $check(!$catalog->allows($missing, $storeId), 'stale quote count with no quote items fails closed');
    $large = $cart(7);
    for ($i = 0; $i < 7; ++$i) {
        $item($large, $main, 1);
    }
    $truncated = $catalog->summary($large, $storeId);
    $check($truncated['more'] && count($truncated['items']) === 5, 'large summaries display at most five items');

    $stock = $om->get(StockResolverInterface::class)->execute(SalesChannelInterface::TYPE_WEBSITE, $store->getWebsite()->getCode());
    $reservation = $om->get(ReservationBuilderInterface::class)->setStockId((int)$stock->getStockId())
        ->setSku($main->getSku())->setQuantity(-29.0)->setMetadata('{"event_type":"order_placed"}')->build();
    $om->get(AppendReservationsInterface::class)->execute([$reservation]);
    $check(!$catalog->allows($quote, $storeId) && !$catalog->summary($quote, $storeId)['items'],
        'reservations can make every line unavailable');
    $db->delete($table('inventory_reservation'), ['sku = ?' => $main->getSku()]);
    $check($catalog->allows($quote, $storeId), 'availability is refreshed after removal of a reservation');

    $variant = $product('variant', 'Cobalt finish', 10, 'simple', 1);
    $configurable = $product('configurable', 'Travel case', 10, 'configurable');
    $relations = $om->get(Configurable::class);
    $relations->saveProducts($configurable, [(int)$variant->getId()]);
    $om->get(Stock::class)->executeRow((int)$configurable->getId());
    $variantCart = $cart(1);
    $parent = $item($variantCart, $configurable, 2);
    $item($variantCart, $variant, 1, $parent);
    $selected = $catalog->summary($variantCart, $storeId);
    $check($selected['allowed'] && count($selected['items']) === 1 && $selected['items'][0]['variant'] === 'Cobalt finish',
        'a configurable product shows its current catalog variant once');
    $relations->saveProducts($configurable, []);
    $check(!$catalog->allows($variantCart, $storeId), 'a detached variant is unavailable even with salable stock');

    $firstChoice = $product('recommend-first', 'Matte <b>cover</b>', 10);
    $secondChoice = $product('recommend-second', 'Storage sleeve', 10);
    $thirdChoice = $product('recommend-third', 'Travel strap', 10);
    $extra = $product('recommend-extra', 'Spare clip', 10);
    $unavailable = $product('recommend-unavailable', 'Unavailable case', 0);
    $disabled = $product('recommend-disabled', 'Disabled cover', 10);
    $resource->saveAttribute($disabled->setStatus(2), 'status');
    $unassigned = $product('recommend-unassigned', 'Different website cover', 10);
    $db->delete($table('catalog_product_website'), ['product_id = ?' => $unassigned->getId()]);
    $relatedOnly = $product('recommend-related-only', 'Related only cover', 10);
    $links = $om->get(LinkResource::class);
    $links->saveProductLinks((int)$main->getId(), [
        $second->getId() => ['position' => 1], $unavailable->getId() => ['position' => 2],
        $disabled->getId() => ['position' => 3], $unassigned->getId() => ['position' => 4],
        $variant->getId() => ['position' => 5], $configurable->getId() => ['position' => 6],
        $firstChoice->getId() => ['position' => 7], $secondChoice->getId() => ['position' => 8],
        $thirdChoice->getId() => ['position' => 9], $extra->getId() => ['position' => 10],
    ], Link::LINK_TYPE_CROSSSELL);
    $links->saveProductLinks((int)$main->getId(), [$relatedOnly->getId() => ['position' => 1]], Link::LINK_TYPE_RELATED);
    $links->saveProductLinks((int)$second->getId(), [
        $firstChoice->getId() => ['position' => 3], $extra->getId() => ['position' => 4],
    ], Link::LINK_TYPE_CROSSSELL);
    $crossSellCart = $cart(2);
    $item($crossSellCart, $main, 1);
    $item($crossSellCart, $second, 1);
    $off = $catalog->summary($crossSellCart, $storeId);
    $check($off['allowed'] && !$off['recommendations'], 'merchant cross-sells are disabled by default');
    $scope->setValue(Recommendations::ENABLED, '1', ScopeInterface::SCOPE_STORE, $storeId);
    $recommended = $catalog->summary($crossSellCart, $storeId);
    $check(array_column($recommended['recommendations'], 'name') === [
        $firstChoice->getName(), $extra->getName(), $secondChoice->getName(),
    ], 'cross-sells are ranked, deduplicated, capped and limited to eligible linked products');
    $fromSalableSources = $catalog->summary($quote, $storeId);
    $check(array_column($fromSalableSources['recommendations'], 'name') === [
        $firstChoice->getName(), $secondChoice->getName(), $thirdChoice->getName(),
    ], 'a cart line with insufficient stock contributes no recommendation links');
    $guestSummary = $catalog->summary($guest, $storeId, true);
    $check(count($guestSummary['recommendations']) === 3 && $guestSummary['recommendations'][0]['name'] === $second->getName(),
        'verified guest cart recommendations exclude only that cart’s contents');
    $host = parse_url($store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true), PHP_URL_HOST);
    foreach ($recommended['recommendations'] as $recommendation) {
        $url = $recommendation['url'];
        $check(parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST) === $host
            && !preg_match('/(?:sid|token|email)=/i', $url), 'cross-sell links are public and HTTPS');
    }
    $emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
    try {
        $recommendationHtml = $om->get(EmailSummary::class)->html($recommended);
    } finally {
        $emulation->stopEnvironmentEmulation();
    }
    $check(str_contains($recommendationHtml, 'Matte &lt;b&gt;cover&lt;/b&gt;')
        && str_contains($recommendationHtml, '<a href="https://'), 'native summary renders escaped cross-sell links');
    $check($off['revision'] !== $recommended['revision'], 'enabling cross-sells changes the rendered content revision');
    $db->delete($table('catalog_product_link'), ['linked_product_id = ?' => $firstChoice->getId(),
        'product_id IN (?)' => [$main->getId(), $second->getId()], 'link_type_id = ?' => Link::LINK_TYPE_CROSSSELL]);
    $updated = $catalog->summary($crossSellCart, $storeId);
    $check($updated['revision'] !== $recommended['revision'] && !in_array($firstChoice->getName(),
        array_column($updated['recommendations'], 'name'), true), 'removing a link invalidates previously rendered recommendations');

    $db->delete($table('catalog_product_website'), ['product_id = ?' => $main->getId()]);
    $check(!$catalog->allows($quote, $storeId), 'website-unassigned catalog entries are excluded');
    echo "Passed $checks catalog checks.\n";
} finally {
    if ($carts) {
        $db->delete($table('quote'), ['entity_id IN (?)' => $carts]);
    }
    if ($customerId) {
        $db->delete($table('customer_entity'), ['entity_id = ?' => $customerId]);
    }
    if ($sources) {
        $db->delete($table('inventory_reservation'), ['sku IN (?)' => array_map(static fn ($source) => $source->getSku(), $sources)]);
        $om->get(SourceItemsDeleteInterface::class)->execute($sources);
    }
    $om->get(Registry::class)->register('isSecureArea', true, true);
    try {
        foreach (array_reverse($products) as $fixture) {
            $resource->delete($fixture);
        }
    } finally {
        $om->get(Registry::class)->unregister('isSecureArea');
    }
}
