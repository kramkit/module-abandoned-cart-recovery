<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Catalog;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Link;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\InventorySalesApi\Api\IsProductSalableForRequestedQtyInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

class Recommendations
{
    public const ENABLED = 'kramkit_cart_recovery/campaign/recommendations';

    private const MAX_PRODUCTS = 3;
    private const MAX_CANDIDATES = 32;
    private const TYPES = ['simple', 'virtual', 'downloadable'];

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly MetadataPool $metadata,
        private readonly CollectionFactory $products,
        private readonly StoreManagerInterface $stores,
        private readonly IsProductSalableForRequestedQtyInterface $salability,
        private readonly Display $display
    ) {
    }

    /** @return list<array{name: string, url: string}> */
    public function forCart(array $lines, array $cartIds, int $storeId, int $stockId): array
    {
        $field = $this->metadata->getMetadata(ProductInterface::class)->getLinkField();
        $sources = array_unique(array_filter(array_map(static fn (array $line): int =>
            (int)$line['product']->getData($field), $lines)));
        if (!$sources) {
            return [];
        }
        $store = $this->stores->getStore($storeId);
        $base = parse_url((string)$store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true));
        if (($base['scheme'] ?? '') !== 'https' || empty($base['host'])) {
            return [];
        }

        $ids = $this->candidates($sources, $cartIds);
        if (!$ids) {
            return [];
        }
        $products = $this->products->create()->setStoreId($storeId)->addStoreFilter($store)->addIdFilter($ids)
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToSelect(['name', 'visibility', 'url_key', 'has_options', 'required_options'])->getItems();
        $selected = [];
        foreach ($ids as $id) {
            $product = $products[$id] ?? null;
            if (!$product || !$product->isVisibleInSiteVisibility() || !in_array($product->getTypeId(), self::TYPES, true)
                || $product->getData('has_options') || $product->getData('required_options')
            ) {
                continue;
            }
            try {
                if (!$this->salability->execute((string)$product->getData('sku'), $stockId, 1.0)->isSalable()) {
                    continue;
                }
                $url = $this->url($product, $store, $base);
                $name = $this->display->title($product);
                if ($url !== '' && $name !== '') {
                    $selected[] = ['name' => $name, 'url' => $url];
                }
            } catch (LocalizedException) {
                continue;
            }
            if (count($selected) === self::MAX_PRODUCTS) {
                break;
            }
        }
        return $selected;
    }

    private function candidates(array $sourceIds, array $cartIds): array
    {
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName(...);
        return $db->fetchCol($db->select()->from(['l' => $table('catalog_product_link')], 'linked_product_id')
            ->joinLeft(['a' => $table('catalog_product_link_attribute')],
                "a.link_type_id = l.link_type_id AND a.product_link_attribute_code = 'position'", [])
            ->joinLeft(['p' => $table('catalog_product_link_attribute_int')],
                'p.link_id = l.link_id AND p.product_link_attribute_id = a.product_link_attribute_id', [])
            ->columns(['position' => new Expression('COALESCE(MIN(p.value), 2147483647)')])
            ->where('l.link_type_id = ?', Link::LINK_TYPE_CROSSSELL)->where('l.product_id IN (?)', $sourceIds)
            ->where('l.linked_product_id NOT IN (?)', $cartIds)->group('l.linked_product_id')
            ->order(['position ASC', 'l.linked_product_id ASC'])->limit(self::MAX_CANDIDATES));
    }

    private function url(Product $product, Store $store, array $base): string
    {
        $url = $product->getUrlInStore([
            '_secure' => true, '_nosid' => true, '_ignore_category' => true, '_current' => false, '_query' => [],
        ]);
        if (!is_string($url) || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]|%0[ad]/i', $url)) {
            return '';
        }
        $parts = parse_url($url);
        $query = $parts['query'] ?? '';
        if (($parts['scheme'] ?? '') !== 'https' || strcasecmp($parts['host'] ?? '', $base['host']) !== 0
            || ($parts['port'] ?? 443) !== ($base['port'] ?? 443) || empty($parts['path'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || ($query !== '' && $query !== '___store=' . rawurlencode($store->getCode()))
        ) {
            return '';
        }
        return $url;
    }
}
