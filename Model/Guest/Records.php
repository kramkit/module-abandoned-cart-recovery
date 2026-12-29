<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Guest;

use KramKit\AbandonedCartRecovery\Model\{Binding, Config, Storage};
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;

class Records
{
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly Storage $storage,
        private readonly Binding $binding,
        private readonly Config $config
    ) {
    }

    public function table(string $suffix = 'guest'): string
    {
        return $this->resources->getTableName('kramkit_cart_' . $suffix);
    }

    public function emailKey(string $address): string
    {
        return $this->binding->guest('recipient', [strtolower(trim($address))]);
    }

    public function stopCode(int $id, int $store, string $key): string
    {
        return $this->binding->guest('stop', [$id, $store, $key]);
    }

    /** Serialize request creation and erasure across carts for one recipient, including an absent block. */
    public function lockRecipient(string $key): void
    {
        $db = $this->storage->db();
        if (!$db->getTransactionLevel()) {
            throw new \LogicException('A guest recipient lock requires a transaction.');
        }
        $db->insertOnDuplicate($this->table('limit'), [
            'bucket' => $this->binding->guest('recipient-lock', [$key]),
            'used' => 1, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400)
        ], ['expires_at']);
    }

    public function blocked(string $key, bool $current = false): bool
    {
        $db = $this->storage->db();
        return (bool)$db->fetchOne($db->select()->from($this->table('guest_block'), 'email_key')
            ->where('email_key = ?', $key)->forUpdate($current));
    }

    /** Counters contain no address, IP or raw quote identifier. */
    public function throttle(string $scope, string $value, int $max, int $window): bool
    {
        $now = time();
        $bucket = $this->binding->guest('limit', [$scope, $value, intdiv($now, $window)]);
        $db = $this->storage->db();
        $db->insertOnDuplicate($this->table('limit'), [
            'bucket' => $bucket, 'used' => 1, 'expires_at' => gmdate('Y-m-d H:i:s', $now + $window)
        ], ['used' => new Expression('used + 1')]);
        return (int)$db->fetchOne($db->select()->from($this->table('limit'), 'used')
            ->where('bucket = ?', $bucket)) <= $max;
    }

    public function row(int $id, bool $lock = false): ?array
    {
        $db = $this->storage->db();
        return $db->fetchRow($db->select()->from($this->table())->where('quote_id = ?', $id)
            ->forUpdate($lock)) ?: null;
    }

    public function find(string $code, int $store, bool $stop = false): int
    {
        if (!preg_match('/\A[0-9a-f]{64}\z/D', $code) || $store < 1) {
            throw new \DomainException();
        }
        $db = $this->storage->db();
        $id = $db->fetchOne($db->select()->from($this->table(), 'quote_id')
            ->where(($stop ? 'stop_key' : 'grant_key') . ' = ?', hash('sha256', $code))
            ->where('store_id = ?', $store));
        if (!$id) {
            throw new \DomainException();
        }
        return (int)$id;
    }

    public function update(int $id, array $data): void
    {
        $this->storage->db()->update($this->table(), $data, ['quote_id = ?' => $id]);
    }

    public function validCart(?array $cart, int $store, bool $allowClaim = false): bool
    {
        return $cart && $store > 0 && (int)$cart['store_id'] === $store && $cart['store_active']
            && !$cart['customer_id'] && !$cart['is_multi_shipping'] && $cart['is_active'] && !$cart['ordered'] && !$cart['reserved_order_id']
            && !$cart['converted_at'] && ($allowClaim || !$cart['claimed'])
            && (int)$cart['items_count'] > 0 && (float)$cart['items_qty'] > 0;
    }

    public function current(?array $cart, array $row, bool $return = false): bool
    {
        $store = (int)$row['store_id'];
        return $this->validCart($cart, $store, $return)
            && $this->config->guests($store) && $this->config->mode($store) === Config::LIVE
            && ($return || (int)$row['delay_minutes'] === $this->config->delayMinutes($store))
            && $row['expires_at'] > gmdate('Y-m-d H:i:s')
            && (!$cart['customer_email'] || hash_equals($row['email_key'], $this->emailKey($cart['customer_email'])))
            && !$this->blocked($row['email_key'])
            && hash_equals($row['cart_key'], $this->fingerprint((int)$row['quote_id']));
    }

    /** Read selections directly to include removed or disabled products hidden by quote loading. */
    public function lines(int $id): array
    {
        $db = $this->storage->db();
        $items = $db->fetchAll($db->select()
            ->from(['i' => $this->resources->getTableName('quote_item')], [
                'item_id', 'parent_item_id', 'product_id', 'product_type', 'qty', 'price', 'sku'
            ])->joinLeft(['o' => $this->resources->getTableName('quote_item_option')],
                "o.item_id = i.item_id AND o.code = 'info_buyRequest'", ['selection' => 'value'])
            ->where('i.quote_id = ?', $id)->order('i.item_id')->limit(251));
        if (count($items) > 250) {
            throw new \DomainException();
        }
        return $items;
    }

    public function fingerprint(int $id): string
    {
        $rows = [];
        foreach ($this->lines($id) as $item) {
            unset($item['price']);
            $rows[] = $item;
        }
        return $this->binding->guest('items', [$id, $rows]);
    }
}
