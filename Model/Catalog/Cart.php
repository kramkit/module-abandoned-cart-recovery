<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Catalog;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\IsProductSalableForRequestedQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Cart
{
    public const SKIP_ANY_UNAVAILABLE = 'kramkit_cart_recovery/campaign/skip_any_unavailable';

    private const MAX_ROWS = 100;
    private const MAX_ITEMS = 5;
    private const STOCK_TYPES = ['simple', 'virtual', 'downloadable'];

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly CollectionFactory $products,
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $scope,
        private readonly StockResolverInterface $stocks,
        private readonly IsProductSalableForRequestedQtyInterface $requestedQty,
        private readonly IsProductSalableInterface $salability,
        private readonly Components $components,
        private readonly Display $display,
        private readonly Recommendations $recommendations
    ) {
    }

    public function allows(int $quoteId, int $storeId, bool $verifiedGuest = false): bool
    {
        return $this->check($quoteId, $storeId, $verifiedGuest)['allowed'];
    }

    /** @return array{items: list<array{name: string, variant: string, qty: string, price: string}>, more: bool, recommendations: list<array{name: string, url: string}>, revision: string, allowed: bool} */
    public function summary(int $quoteId, int $storeId, bool $verifiedGuest = false): array
    {
        $checked = $this->check($quoteId, $storeId, $verifiedGuest);
        $available = $checked['lines'];
        $items = $available ? $this->display->items(array_slice($available, 0, self::MAX_ITEMS), $storeId) : [];
        $related = [];
        if ($checked['allowed'] && $this->scope->isSetFlag(Recommendations::ENABLED, ScopeInterface::SCOPE_STORE, $storeId)) {
            $related = $this->recommendations->forCart($available, $checked['product_ids'], $storeId, $checked['stock_id']);
        }
        $content = ['items' => $items, 'more' => count($available) > self::MAX_ITEMS, 'recommendations' => $related];
        return $content + [
            'revision' => hash('sha256', json_encode($content, JSON_THROW_ON_ERROR)),
            'allowed' => $checked['allowed'],
        ];
    }

    private function check(int $quoteId, int $storeId, bool $verifiedGuest): array
    {
        $empty = ['allowed' => false, 'lines' => []];
        $rows = $this->rows($quoteId, $storeId, $verifiedGuest);
        if (!$rows || count($rows) > self::MAX_ROWS) {
            return $empty;
        }
        $parents = $children = [];
        foreach ($rows as $row) {
            if ($row['parent_item_id'] === null) {
                $parents[$row['item_id']] = $row;
            } else {
                $children[$row['parent_item_id']][] = $row;
            }
        }
        if (!$parents || count($parents) !== (int)$rows[0]['items_count'] || array_diff_key($children, $parents)) {
            return $empty;
        }

        try {
            $store = $this->stores->getStore($storeId);
            if ($storeId < 1 || !$store->getIsActive()) {
                return $empty;
            }
            $stock = $this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, $store->getWebsite()->getCode());
            $stockId = (int)$stock->getStockId();
        } catch (LocalizedException) {
            return $empty;
        }
        $ids = array_unique(array_filter(array_map('intval', array_column($rows, 'product_id'))));
        $products = $this->products->create()->setStoreId($storeId)->addStoreFilter($store)
            ->addIdFilter($ids)
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToSelect(['name', 'visibility', 'price', 'has_options', 'required_options'])->getItems();
        $lines = $totals = [];
        foreach ($parents as $itemId => $row) {
            $line = $this->line($row, $children[$itemId] ?? [], $products, $stockId);
            if (!$line) {
                continue;
            }
            $lines[] = $line;
            foreach ($line['demand'] as $sku => $qty) {
                $totals[$sku] = ($totals[$sku] ?? 0.0) + $qty;
            }
        }
        $salable = [];
        foreach ($totals as $sku => $qty) {
            try {
                if ($this->requestedQty->execute((string)$sku, $stockId, $qty)->isSalable()) {
                    $salable[$sku] = true;
                }
            } catch (LocalizedException) {
                continue;
            }
        }
        $available = array_values(array_filter($lines, static fn (array $line): bool =>
            !array_diff_key($line['demand'], $salable)));
        $strict = $this->scope->isSetFlag(self::SKIP_ANY_UNAVAILABLE, ScopeInterface::SCOPE_STORE, $storeId);
        return ['allowed' => $available && (!$strict || count($available) === count($parents)), 'lines' => $available,
            'product_ids' => $ids, 'stock_id' => $stockId];
    }

    private function rows(int $quoteId, int $storeId, bool $verifiedGuest): array
    {
        $db = $this->resources->getConnection();
        $select = $db->select()->from(['q' => $this->resources->getTableName('quote')], 'items_count')
            ->join(['i' => $this->resources->getTableName('quote_item')], 'i.quote_id = q.entity_id', [
                'item_id', 'parent_item_id', 'product_id', 'product_type', 'qty',
            ])->where('q.entity_id = ?', $quoteId)->where('q.store_id = ?', $storeId)
            ->where('q.is_active = 1')->order('i.item_id ASC')->limit(self::MAX_ROWS + 1);
        if ($verifiedGuest) {
            // The verified guest worker holds the email permission and ownership checks.
            $select->where('COALESCE(q.customer_id, 0) = 0');
        } else {
            $select->where('q.customer_is_guest = 0 AND q.customer_id > 0');
        }
        return $db->fetchAll($select);
    }

    private function line(array $row, array $children, array $products, int $stockId): ?array
    {
        $parent = $products[$row['product_id']] ?? null;
        $qty = (float)$row['qty'];
        if (!$parent instanceof Product || !$parent->isVisibleInSiteVisibility()
            || $parent->getTypeId() !== $row['product_type'] || !is_finite($qty) || $qty <= 0
        ) {
            return null;
        }
        $variant = null;
        if (in_array($parent->getTypeId(), self::STOCK_TYPES, true)) {
            if ($children || (string)$parent->getData('sku') === '') {
                return null;
            }
            $demand = [(string)$parent->getData('sku') => $qty];
        } else {
            try {
                if (!$this->components->match($parent, $children)
                    || !$this->salability->execute((string)$parent->getData('sku'), $stockId)
                ) {
                    return null;
                }
            } catch (LocalizedException) {
                return null;
            }
            $demand = [];
            foreach ($children as $child) {
                $product = $products[$child['product_id']] ?? null;
                $units = $qty * (float)$child['qty'];
                if (!$product instanceof Product || $product->getTypeId() !== $child['product_type']
                    || !in_array($product->getTypeId(), self::STOCK_TYPES, true) || !is_finite($units) || $units <= 0
                    || (string)$product->getData('sku') === ''
                ) {
                    return null;
                }
                $sku = (string)$product->getData('sku');
                $demand[$sku] = ($demand[$sku] ?? 0.0) + $units;
                if ($parent->getTypeId() === 'configurable') {
                    $variant = $product;
                }
            }
        }
        return ['product' => $parent, 'variant' => $variant, 'qty' => $qty, 'demand' => $demand];
    }
}
