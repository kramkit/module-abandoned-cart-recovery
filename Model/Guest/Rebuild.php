<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Guest;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\InventorySalesApi\Api\AreProductsSalableForRequestedQtyInterface;
use Magento\InventorySalesApi\Api\Data\IsProductSalableForRequestedQtyRequestInterfaceFactory;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\Quote\Model\{Quote, QuoteFactory};
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\StoreManagerInterface;

class Rebuild
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly QuoteFactory $quotes,
        private readonly ProductRepositoryInterface $products,
        private readonly Selection $selection,
        private readonly StockResolverInterface $stocks,
        private readonly AreProductsSalableForRequestedQtyInterface $salability,
        private readonly IsProductSalableForRequestedQtyRequestInterfaceFactory $quantities
    ) {
    }

    public function fresh(int $store): Quote
    {
        return $this->quotes->create()->setStore($this->stores->getStore($store))
            ->setCustomerIsGuest(true)->setCustomerGroupId(0)->setIsActive(true);
    }

    /** Preview each parent in isolation so one unavailable option cannot poison the other lines. */
    public function inspect(array $rows, int $store): array
    {
        $lines = $accepted = $children = [];
        foreach ($rows as $item) {
            if ($item['parent_item_id']) {
                $children[$item['parent_item_id']][] = (int)$item['product_id'];
            }
        }
        foreach ($rows as $item) {
            if ($item['parent_item_id']) {
                continue;
            }
            $line = ['name' => (string)__('Unavailable item'), 'qty' => (float)$item['qty'],
                'price' => null, 'state' => 'unavailable', 'variant' => ''];
            try {
                $product = $this->product((int)$item['product_id'], $store);
                $line['name'] = (string)$product->getName();
                $options = [];
                foreach ($product->getOptions() ?? [] as $option) {
                    if (in_array($option->getType(), ['drop_down', 'radio', 'checkbox', 'multiple'], true)) {
                        foreach ($option->getValues() ?? [] as $value) {
                            $options[(int)$option->getId()][] = (int)$value->getOptionTypeId();
                        }
                    }
                }
                if ($product->getTypeId() !== $item['product_type']) {
                    throw new \DomainException();
                }
                $buy = $this->selection->read($item, $options);
                $probe = $this->fresh($store);
                $added = $this->add($probe, $product, $buy);
                $expected = $children[$item['item_id']] ?? [];
                $actual = array_map(static fn ($child) => (int)$child->getProductId(), $added->getChildren() ?: []);
                sort($expected);
                sort($actual);
                if ($actual !== $expected || abs((float)$added->getQty() - $line['qty']) > 0.00001) {
                    throw new \DomainException();
                }
                $this->validate($probe);
                $line['price'] = round((float)$probe->getSubtotal() / $line['qty'], 4);
                $line['variant'] = (string)$added->getSku();
                $line['state'] = abs($line['price'] - (float)$item['price']) > 0.0001 ? 'repriced' : 'available';
                $accepted[] = $buy;
            } catch (\DomainException|\JsonException|\TypeError) {
                $line['state'] = 'reselect';
            } catch (\Magento\Framework\Exception\LocalizedException) {
                $line['state'] = 'unavailable';
            }
            $lines[] = $line;
        }
        return [$lines, $accepted];
    }

    public function apply(Quote $destination, array $requests, int $store): void
    {
        foreach ($requests as $buy) {
            $this->add($destination, $this->product($buy['product'], $store), $buy);
        }
        $this->validate($destination);
    }

    private function product(int $id, int $store): Product
    {
        $product = $this->products->getById($id, false, $store, true);
        if ((int)$product->getStatus() !== 1 || !$product->isVisibleInSiteVisibility()
            || !in_array((int)$this->stores->getStore($store)->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true)) {
            throw new \Magento\Framework\Exception\LocalizedException(__('The item is unavailable in this store.'));
        }
        return $product;
    }

    private function add(Quote $quote, Product $product, array $buy): Item
    {
        $added = $quote->addProduct($product, new DataObject($buy));
        if (!$added instanceof Item || $added->getHasError()) {
            throw new \DomainException();
        }
        return $added;
    }

    private function validate(Quote $quote): void
    {
        // Unsaved quotes have no addresses until they are initialized. Totals iterate over these addresses.
        $quote->getBillingAddress();
        if (!$quote->isVirtual()) {
            $quote->getShippingAddress();
        }
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        if ($quote->getHasError() || !$quote->getAllVisibleItems()) {
            throw new \Magento\Framework\Exception\LocalizedException(__('Check current cart availability.'));
        }
        $qty = [];
        foreach ($quote->getAllItems() as $item) {
            if ($item->getHasError()) {
                throw new \Magento\Framework\Exception\LocalizedException(__('Check the item quantity.'));
            }
            if (!$item->getHasChildren()) {
                $sku = (string)$item->getProduct()->getData('sku');
                $qty[$sku] = ($qty[$sku] ?? 0.0) + (float)$item->getTotalQty();
            }
        }
        $stock = $this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, $quote->getStore()->getWebsite()->getCode());
        $requests = [];
        foreach ($qty as $sku => $amount) {
            $requests[] = $this->quantities->create(['sku' => (string)$sku, 'qty' => $amount]);
        }
        $results = $this->salability->execute($requests, (int)$stock->getStockId());
        if (!$qty || count($results) !== count($requests)) {
            throw new \DomainException();
        }
        foreach ($results as $result) {
            if (!$result->isSalable()) {
                throw new \Magento\Framework\Exception\LocalizedException(__('Insufficient stock for this cart.'));
            }
        }
    }
}
