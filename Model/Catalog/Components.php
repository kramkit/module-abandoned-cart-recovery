<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Catalog;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;

class Components
{
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly MetadataPool $metadata
    ) {
    }

    /** Verify the product identities against current catalog relationships. */
    public function match(Product $parent, array $children): bool
    {
        $db = $this->resources->getConnection();
        $link = $this->metadata->getMetadata(ProductInterface::class)->getLinkField();
        $parentId = (int)$parent->getData($link);
        $ids = array_column($children, 'product_id');
        if ($parent->getTypeId() === 'configurable') {
            return count($children) === 1 && (bool)$db->fetchOne($db->select()
                ->from($this->resources->getTableName('catalog_product_super_link'), 'link_id')
                ->where('parent_id = ?', $parentId)->where('product_id = ?', reset($ids))->limit(1));
        }
        if ($parent->getTypeId() !== 'bundle' || !$children || count(array_unique($ids)) !== count($ids)) {
            return false;
        }

        // A bundle may reuse a product in several options. The product identity alone then cannot
        // identify the selection, so we leave the item for review in the storefront cart.
        $options = $this->resources->getTableName('catalog_product_bundle_option');
        $selections = $this->resources->getTableName('catalog_product_bundle_selection');
        $matches = $db->fetchAll($db->select()->from(['o' => $options], ['option_id', 'type'])
            ->join(['s' => $selections], 's.option_id = o.option_id', [
                'product_id', 'selection_qty', 'selection_can_change_qty',
            ])->where('o.parent_id = ?', $parentId)->where('s.product_id IN (?)', $ids)->limit(count($ids) + 1));
        if (count($matches) !== count($children)) {
            return false;
        }
        $byProduct = array_column($matches, null, 'product_id');
        $selected = [];
        foreach ($children as $child) {
            $match = $byProduct[$child['product_id']] ?? null;
            if (!$match || (isset($selected[$match['option_id']]) && in_array($match['type'], ['select', 'radio'], true))
                || (!(int)$match['selection_can_change_qty'] && (float)$match['selection_qty'] !== (float)$child['qty'])
            ) {
                return false;
            }
            $selected[$match['option_id']] = true;
        }
        return !$db->fetchOne($db->select()->from($options, 'option_id')->where('parent_id = ?', $parentId)
            ->where('required = 1')->where('option_id NOT IN (?)', array_keys($selected))->limit(1));
    }
}
