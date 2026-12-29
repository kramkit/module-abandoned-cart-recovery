<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Model\Guest\{Rebuild, Records};
use Magento\Bundle\Api\Data\{LinkInterfaceFactory as BundleLinkFactory, OptionInterfaceFactory as BundleOptionFactory};
use Magento\Catalog\Api\Data\{ProductCustomOptionInterfaceFactory, ProductCustomOptionValuesInterfaceFactory};
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Model\Indexer\Stock;
use Magento\ConfigurableProduct\Helper\Product\Options\Factory as ConfigurableOptions;
use Magento\Downloadable\Model\Link as DownloadLink;
use Magento\Downloadable\Model\ResourceModel\Link as DownloadLinkResource;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\App\{Area, Bootstrap, ResourceConnection, State};
use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\Registry;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\Quote\Api\CartRepositoryInterfaceFactory;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\StoreManagerInterface;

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
$websiteId = (int)$store->getWebsiteId();
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($db->fetchOne($db->select()->from($resource->getTableName('quote'), 'COUNT(*)'))) {
    throw new RuntimeException('Use a disposable Magento installation with no existing quotes.');
}

$suffix = bin2hex(random_bytes(6));
$attributeCode = 'recovery_finish_' . $suffix;
$prefix = 'recovery-' . $suffix . '-';
$products = $om->get(ProductRepositoryInterface::class);
$stock = $om->get(Stock::class);
$carts = $om->get(CartRepositoryInterfaceFactory::class)->create();
$rebuild = $om->get(Rebuild::class);
$records = $om->get(Records::class);
$eav = $om->get(EavConfig::class);
$setup = $om->get(EavSetupFactory::class)->create();
$attributeSet = (int)$eav->getEntityType(Product::ENTITY)->getDefaultAttributeSetId();
$checks = 0;
$check = static function (bool $passed, string $description) use (&$checks): void {
    if (!$passed) {
        throw new RuntimeException('Failed check: ' . $description);
    }
    ++$checks;
};
$near = static fn ($actual, float $expected): bool => abs((float)$actual - $expected) < 0.0001;
$product = static function (string $key, string $name, string $type, float $price, int $visibility = 4) use (
    $om, $websiteId, $attributeSet, $prefix
): Product {
    return $om->create(Product::class)->setStoreId(0)->setWebsiteIds([$websiteId])->setAttributeSetId($attributeSet)
        ->setSku($prefix . $key)->setUrlKey($prefix . $key)->setName($name)->setTypeId($type)->setPrice($price)
        ->setWeight(1)->setStatus(1)->setVisibility($visibility)->setTaxClassId(0)->setStockData([
            'qty' => 30, 'is_in_stock' => 1, 'use_config_manage_stock' => 0, 'manage_stock' => 1,
            'use_config_backorders' => 0, 'backorders' => 0,
        ]);
};
$skus = [];
$save = static function (Product $fixture) use ($om, $products, $stock, &$skus): Product {
    $skus[] = $fixture->getSku();
    $saved = $products->save($fixture);
    if (in_array($saved->getTypeId(), ['simple', 'downloadable'], true)) {
        $sourceItem = $om->get(SourceItemInterfaceFactory::class)->create();
        $sourceItem->setSourceCode($om->get(DefaultSourceProviderInterface::class)->getCode());
        $sourceItem->setSku($saved->getSku());
        $sourceItem->setQuantity(30);
        $sourceItem->setStatus(1);
        $om->get(SourceItemsSaveInterface::class)->execute([$sourceItem]);
    }
    $stock->executeRow((int)$saved->getId());
    return $saved;
};
$load = static fn (Product $fixture): Product => $products->getById((int)$fixture->getId(), false, $storeId, true);
$add = static function (Quote $quote, Product $fixture, array $request) use ($load): void {
    $result = $quote->addProduct($load($fixture), new DataObject(['product' => (int)$fixture->getId()] + $request));
    if (!$result instanceof Item || $result->getHasError()) {
        throw new RuntimeException('Cannot add ' . $fixture->getName() . ' to the source cart. ' .
            (is_string($result) ? $result : 'Check the fixture configuration.'));
    }
};
$quotes = [];
$attributeCreated = false;
try {
    if ($setup->getAttributeId(Product::ENTITY, $attributeCode)) {
        throw new RuntimeException('The fixture attribute already exists.');
    }
    $attributeCreated = true;
    $setup->addAttribute(Product::ENTITY, $attributeCode, [
        'label' => 'Travel Case Finish', 'type' => 'int', 'input' => 'select',
        'global' => ScopedAttributeInterface::SCOPE_GLOBAL, 'visible' => true,
        'user_defined' => true, 'required' => false, 'option' => ['values' => ['Charcoal', 'Copper']],
    ]);
    $setup->addAttributeToSet(Product::ENTITY, $attributeSet, $setup->getDefaultAttributeGroupId(Product::ENTITY, $attributeSet), $attributeCode);
    $eav->clear();
    $attribute = $eav->getAttribute(Product::ENTITY, $attributeCode);
    $attributeId = (int)$attribute->getId();
    $finishes = [];
    foreach ($attribute->getSource()->getAllOptions(false) as $option) {
        $finishes[$option['label']] = (int)$option['value'];
    }
    $check($attributeId > 0 && !empty($finishes['Charcoal']) && !empty($finishes['Copper']), 'variant attribute choices');
    $charcoal = $save($product('charcoal', 'Charcoal travel case', 'simple', 19, 1)->setData($attributeCode, $finishes['Charcoal']));
    $copper = $save($product('copper', 'Copper travel case', 'simple', 29, 1)->setData($attributeCode, $finishes['Copper']));
    $configurable = $product('case', 'Travel case', 'configurable', 0);
    $configurable->getExtensionAttributes()->setConfigurableProductOptions($om->get(ConfigurableOptions::class)->create([[
        'attribute_id' => $attributeId, 'label' => 'Finish', 'position' => 0,
        'values' => array_map(static fn (int $id): array => ['value_index' => $id], array_values($finishes)),
    ]]));
    $configurable->getExtensionAttributes()->setConfigurableProductLinks([(int)$charcoal->getId(), (int)$copper->getId()]);
    $configurable = $save($configurable);

    $bundle = $product('kit', 'Weekend essentials kit', 'bundle', 47);
    $bundle->setPriceType(1)->setSkuType(1)->setWeightType(0)->setShipmentType(0)->setPriceView(0);
    $bundleLinks = [];
    foreach ([$charcoal, $copper] as $position => $component) {
        $bundleLinks[] = $om->get(BundleLinkFactory::class)->create()->setSku($component->getSku())
            ->setQty(1)->setCanChangeQuantity(true)->setIsDefault($position === 0)->setPosition($position)
            ->setPrice(0)->setPriceType(0);
    }
    $bundle->getExtensionAttributes()->setBundleProductOptions([
        $om->get(BundleOptionFactory::class)->create()->setSku($bundle->getSku())->setTitle('Included travel case')
            ->setType('select')->setRequired(true)->setPosition(0)->setProductLinks($bundleLinks),
    ]);
    $bundle = $save($bundle);
    [$caseChoice] = $load($bundle)->getExtensionAttributes()->getBundleProductOptions();
    $bundleOption = (int)$caseChoice->getOptionId();
    $selectionIds = [];
    foreach ($caseChoice->getProductLinks() as $link) {
        $selectionIds[$link->getSku()] = (int)$link->getId();
    }
    $bundleSelection = $selectionIds[$copper->getSku()];
    $check($bundleOption > 0 && $bundleSelection > 0, 'bundle choice IDs');

    $download = $product('guide', 'Weekend packing guide', 'downloadable', 8)
        ->unsetData('weight')->setLinksPurchasedSeparately(true)->setLinksExist(1);
    $download = $save($download);
    $downloadLinks = [];
    // Store synthetic link metadata without changing the deployment URL allowlist or writing media files.
    foreach (['Checklist' => 3, 'Packing guide' => 6] as $title => $price) {
        $link = $om->create(DownloadLink::class)->setProductId((int)$download->getId())->setStoreId(0)->setWebsiteId(0)
            ->setTitle($title)->setPrice($price)->setSortOrder($price)->setLinkType('url')->setIsShareable(0)
            ->setNumberOfDownloads(3)->setLinkUrl('https://downloads.example.invalid/guide-' . $price . '.pdf');
        $linkResource = $om->get(DownloadLinkResource::class);
        $linkResource->save($link);
        $linkResource->saveItemTitleAndPrice($link);
        $downloadLinks[$title] = (int)$link->getId();
    }

    $custom = $product('tag', 'Luggage tag', 'simple', 25)->setHasOptions(true)->setRequiredOptions(true);
    $options = $om->get(ProductCustomOptionInterfaceFactory::class);
    $values = $om->get(ProductCustomOptionValuesInterfaceFactory::class);
    $custom->setOptions([
        $options->create()->setProductSku($custom->getSku())->setTitle('Hardware')->setType('drop_down')
            ->setIsRequire(true)->setSortOrder(0)->setValues([
                $values->create()->setTitle('Steel')->setPrice(0)->setPriceType('fixed')->setSortOrder(0),
                $values->create()->setTitle('Brass')->setPrice(3)->setPriceType('fixed')->setSortOrder(1),
            ]),
        $options->create()->setProductSku($custom->getSku())->setTitle('Engraving')->setType('field')
            ->setIsRequire(false)->setSortOrder(1)->setPrice(0)->setPriceType('fixed')->setMaxCharacters(60),
    ]);
    $custom = $save($custom);
    $loadedOptions = [];
    foreach ($load($custom)->getOptions() as $option) {
        $loadedOptions[$option->getTitle()] = $option;
    }
    $hardware = (int)$loadedOptions['Hardware']->getOptionId();
    $engraving = (int)$loadedOptions['Engraving']->getOptionId();
    $brass = 0;
    foreach ($loadedOptions['Hardware']->getValues() as $value) {
        if ($value->getTitle() === 'Brass') {
            $brass = (int)$value->getOptionTypeId();
        }
    }
    $check($hardware > 0 && $engraving > 0 && $brass > 0, 'custom option IDs');

    $source = $quotes[] = $rebuild->fresh($storeId);
    $add($source, $configurable, ['qty' => 1, 'super_attribute' => [$attributeId => $finishes['Copper']]]);
    $add($source, $bundle, ['qty' => 2, 'bundle_option' => [$bundleOption => $bundleSelection],
        'bundle_option_qty' => [$bundleOption => 3]]);
    $add($source, $download, ['qty' => 1, 'links' => [$downloadLinks['Packing guide']]]);
    $add($source, $custom, ['qty' => 2, 'options' => [$hardware => $brass], 'form_key' => 'source-browser']);
    $add($source, $custom, ['qty' => 1, 'options' => [$hardware => $brass, $engraving => 'Sample text for a gift']]);
    $source->getBillingAddress();
    $source->getShippingAddress();
    $source->collectTotals();
    $carts->save($source);
    $rows = $records->lines((int)$source->getId());
    $check(count($rows) === 7, 'five persisted selections and two child items');

    $om->get(ProductResource::class)->saveAttribute($custom->setPrice(31), 'price');
    [$lines, $requests] = $rebuild->inspect($rows, $storeId);
    $check(array_column($lines, 'state') === ['available', 'available', 'available', 'repriced', 'reselect'],
        'review states ' . json_encode(array_column($lines, 'state'), JSON_THROW_ON_ERROR));
    $check($near($lines[0]['price'], 29) && $near($lines[1]['price'], 47) && $near($lines[2]['price'], 14),
        'unit prices for the exact variant, fixed bundle and selected download');
    $check($near($lines[3]['price'], 34) && $lines[4]['price'] === null, 'current dropdown surcharge and private text rejection');
    $check(count($requests) === 4 && $requests[0]['super_attribute'] === [$attributeId => $finishes['Copper']]
        && $requests[1]['bundle_option'] === [$bundleOption => $bundleSelection]
        && $requests[1]['bundle_option_qty'] === [$bundleOption => 3.0]
        && $requests[2]['links'] === [$downloadLinks['Packing guide']]
        && $requests[3] === ['qty' => 2.0, 'product' => (int)$custom->getId(), 'options' => [$hardware => $brass]],
        'only validated catalogue selections and recorded quantities');

    $changed = $rows;
    foreach ($changed as &$row) {
        if ((int)$row['product_id'] === (int)$configurable->getId()) {
            $selection = json_decode($row['selection'], true, 16, JSON_THROW_ON_ERROR);
            $selection['super_attribute'][$attributeId] = $finishes['Charcoal'];
            $row['selection'] = json_encode($selection, JSON_THROW_ON_ERROR);
        }
    }
    unset($row);
    [$changedLines, $changedRequests] = $rebuild->inspect($changed, $storeId);
    $check($changedLines[0]['state'] === 'reselect' && count($changedRequests) === 3,
        'a different valid child does not replace the recorded variant');

    $restored = $quotes[] = $rebuild->fresh($storeId);
    $rebuild->apply($restored, $requests, $storeId);
    $carts->save($restored);
    $restored = $carts->getActive((int)$restored->getId());
    $items = [];
    foreach ($restored->getAllVisibleItems() as $item) {
        $items[(int)$item->getProductId()] = $item;
    }
    $check(count($items) === 4 && $near($restored->getSubtotal(), 29 + 2 * 47 + 14 + 2 * 34),
        'saved destination includes all accepted items at current prices');
    $variant = $items[(int)$configurable->getId()];
    $kit = $items[(int)$bundle->getId()];
    $variantChildren = array_values($variant->getChildren() ?: []);
    $kitChildren = array_values($kit->getChildren() ?: []);
    $check(count($variantChildren) === 1 && (int)$variantChildren[0]->getProductId() === (int)$copper->getId()
        && $near($variant->getQty(), 1) && count($kitChildren) === 1
        && (int)$kitChildren[0]->getProductId() === (int)$copper->getId() && $near($kit->getQty(), 2)
        && $near($kitChildren[0]->getTotalQty(), 6), 'saved child selections and bundle component quantity');
    $check((int)$items[(int)$download->getId()]->getOptionByCode('downloadable_link_ids')?->getValue()
        === $downloadLinks['Packing guide'], 'only the selected downloadable link is restored');
    $tag = $items[(int)$custom->getId()];
    $check((int)$tag->getOptionByCode('option_' . $hardware)?->getValue() === $brass && $near($tag->getQty(), 2)
        && !$tag->getOptionByCode('option_' . $engraving) && !$tag->getBuyRequest()->hasData('form_key'),
        'saved dropdown choice without free text or source form key');
} finally {
    $cleanupErrors = [];
    $cleanup = static function (Closure $operation) use (&$cleanupErrors): void {
        try {
            $operation();
        } catch (Throwable $error) {
            $cleanupErrors[] = $error->getMessage();
        }
    };
    foreach ($quotes as $quote) {
        if ($quote->getId()) {
            $cleanup(static fn () => $carts->delete($quote));
        }
    }
    $om->get(Registry::class)->register('isSecureArea', true, true);
    foreach (array_reverse($skus) as $sku) {
        $cleanup(static function () use ($products, $sku): void {
            try {
                $products->deleteById($sku);
            } catch (NoSuchEntityException) {
                // A failed fixture save may not have assigned a product ID.
            }
        });
    }
    if ($attributeCreated) {
        $cleanup(static fn () => $setup->removeAttribute(Product::ENTITY, $attributeCode));
        $cleanup(static fn () => $eav->clear());
    }
    if ($cleanupErrors) {
        throw new RuntimeException('Fixture cleanup failed: ' . implode(' | ', $cleanupErrors));
    }
}
echo "$checks native guest selection checks passed.\n";
