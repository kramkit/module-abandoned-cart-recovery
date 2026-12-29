<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model;

use Magento\Customer\Model\Config\Share;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;

class Storage
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Share $share
    ) {
    }

    public function db(): AdapterInterface
    {
        $db = $this->resource->getConnection();
        if ($db !== $this->resource->getConnection('checkout') || $db !== $this->resource->getConnection('sales')) {
            throw new \RuntimeException('Cart reminders require a shared checkout, sales and customer database.');
        }
        return $db;
    }

    public function table(): string
    {
        return $this->resource->getTableName('kramkit_cart_reminder');
    }

    public function carts(): Select
    {
        $db = $this->db();
        $orders = $db->select()->from($this->resource->getTableName('sales_order'), 'entity_id')
            ->where('quote_id = q.entity_id');
        return $db->select()->from(['q' => $this->resource->getTableName('quote')], [
            'entity_id', 'store_id', 'customer_id', 'is_active', 'items_count', 'items_qty',
            'customer_is_guest', 'customer_email', 'is_multi_shipping', 'reserved_order_id', 'updated_at', 'converted_at',
            'ordered' => new Expression('EXISTS (' . $orders . ')')
        ])->joinLeft(['h' => $this->resource->getTableName('kramkit_cart_handoff')], 'h.quote_id = q.entity_id', [
            'claimed' => 'quote_id'
        ])->joinLeft(['s' => $this->resource->getTableName('store')], 's.store_id = q.store_id', [
            'store_active' => 'is_active'
        ])->joinLeft(['c' => $this->resource->getTableName('customer_entity')], 'c.entity_id = q.customer_id', [
            'email', 'confirmation', 'account_active' => 'is_active',
            'website_match' => new Expression($this->share->isWebsiteScope() ? 'c.website_id = s.website_id' : '1')
        ]);
    }

    public function cart(int $id): ?array
    {
        $row = $this->db()->fetchRow($this->carts()->where('q.entity_id = ?', $id));
        return $row ?: null;
    }

    public function request(int $id, bool $lock = false): ?array
    {
        $db = $this->db();
        $row = $db->fetchRow($db->select()->from($this->table())->where('quote_id = ?', $id)->forUpdate($lock));
        return $row ?: null;
    }

    /** Both storefront changes and cron use the same quote-first lock order. */
    public function locked(int $id, callable $operation, int $other = 0): mixed
    {
        $db = $this->db();
        if ($db->getTransactionLevel() !== 0) {
            throw new \LogicException('Cart reminder changes require an independent transaction.');
        }
        $db->beginTransaction();
        try {
            // Lock only the quote, never the store row shared by every cart in this view.
            $ids = array_unique(array_filter([$id, $other]));
            sort($ids);
            foreach ($ids as $quoteId) {
                $db->fetchOne($db->select()->from($this->resource->getTableName('quote'), 'entity_id')
                    ->where('entity_id = ?', $quoteId)->forUpdate(true));
            }
            $request = $this->request($id, true);
            $result = $operation($this->cart($id), $request);
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /** Called inside locked(). Only this ID survives after request history expires. */
    public function claim(int $id): void
    {
        if (!$this->db()->getTransactionLevel() || !$this->transition($id, 'pending', 'sending')) {
            throw new \LogicException('Cannot claim this cart reminder.');
        }
        $this->db()->insert($this->resource->getTableName('kramkit_cart_handoff'), ['quote_id' => $id]);
    }

    public function transition(int $id, string $from, string $to, ?int $next = null): bool
    {
        $data = ['status' => $to, 'updated_at' => gmdate('Y-m-d H:i:s')];
        if ($next !== null) {
            $data['due_at'] = gmdate('Y-m-d H:i:s', $next);
        }
        return $this->db()->update($this->table(), $data, ['quote_id = ?' => $id, 'status = ?' => $from]) === 1;
    }
}
