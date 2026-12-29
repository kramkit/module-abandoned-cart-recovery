<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

use KramKit\AbandonedCartRecovery\Model\Storage;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Registry
{
    public function __construct(
        private readonly Storage $storage,
        private readonly ResourceConnection $resource,
        private readonly Share $share,
        private readonly DeploymentConfig $deployment
    ) {
    }

    public function db(): AdapterInterface
    {
        return $this->storage->db();
    }

    public function table(string $name): string
    {
        return $this->resource->getTableName('kramkit_recovery_channel_' . $name);
    }

    public function customer(int $store, int $customer): ?array
    {
        $query = $this->db()->select()->from(
            ['c' => $this->resource->getTableName('customer_entity')],
            ['email']
        )->joinInner(
            ['s' => $this->resource->getTableName('store')],
            $this->db()->quoteInto('s.store_id = ?', $store),
            []
        )->where('c.entity_id = ?', $customer)
            ->where('c.is_active = 1')->where("c.confirmation IS NULL OR c.confirmation = ''")->where('s.is_active = 1');
        if ($this->share->isWebsiteScope()) {
            $query->where('c.website_id = s.website_id');
        }
        return $this->db()->fetchRow($query) ?: null;
    }

    /** Calls from a campaign transaction take part in the caller's commit. */
    public function locked(int $customer, callable $operation): mixed
    {
        $db = $this->db();
        $own = $db->getTransactionLevel() === 0;
        if ($own) {
            $db->beginTransaction();
        }
        try {
            $exists = (bool)$db->fetchOne($db->select()
                ->from($this->resource->getTableName('customer_entity'), 'entity_id')
                ->where('entity_id = ?', $customer)->forUpdate(true));
            $result = $operation($exists);
            if ($own) {
                $db->commit();
            }
            return $result;
        } catch (\Throwable $error) {
            if ($own) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    public function permission(int $store, int $customer, string $channel): ?array
    {
        return $this->db()->fetchRow($this->db()->select()->from($this->table('permission'))
            ->where('store_id = ?', $store)->where('customer_id = ?', $customer)->where('channel = ?', $channel)) ?: null;
    }

    public function blocked(array $keys): bool
    {
        return (bool)$this->db()->fetchOne($this->db()->select()->from($this->table('block'), 'block_key')
            ->where('block_key IN (?)', $keys)->limit(1));
    }

    public function block(string $key, string $reason): void
    {
        $this->db()->insertOnDuplicate($this->table('block'), [
            'block_key' => $key,
            'reason' => $reason,
            'created_at' => gmdate('Y-m-d H:i:s')
        ], ['block_key']);
    }

    public function accountKey(int $customer, string $channel = 'all'): string
    {
        return $this->secretHash('account:' . $channel . ':' . $customer);
    }

    public function endpointKey(string $channel, string $endpoint): string
    {
        return $this->secretHash('endpoint:' . $channel . ':' . $endpoint);
    }

    public function challengeKey(string $revision, string $code): string
    {
        return $this->secretHash('challenge:' . $revision . ':' . $code);
    }

    public function job(string $id, bool $lock = false): ?array
    {
        return $this->db()->fetchRow($this->db()->select()->from($this->table('job'))
            ->where('dispatch_id = ?', $id)->forUpdate($lock)) ?: null;
    }

    public function queue(array $job): void
    {
        $this->db()->insertOnDuplicate($this->table('job'), $job, ['dispatch_id']);
    }

    public function changeJob(string $id, string $expected, array $data): bool
    {
        return $this->db()->update(
            $this->table('job'),
            $data + ['updated_at' => gmdate('Y-m-d H:i:s')],
            ['dispatch_id = ?' => $id, 'status = ?' => $expected]
        ) === 1;
    }

    public function due(int $limit): array
    {
        return $this->db()->fetchCol($this->db()->select()->from($this->table('job'), 'dispatch_id')
            ->where('status = ?', 'queued')->where('due_at <= ?', time())->order(['due_at', 'dispatch_id'])->limit($limit));
    }

    public function pendingAccounting(int $limit): array
    {
        return $this->db()->fetchAll($this->db()->select()->from(
            $this->table('job'),
            ['dispatch_id', 'store_id', 'customer_id', 'delivery_key', 'accounting', 'status']
        )->where('accounting IN (?)', ['accepted', 'terminal'])->order(['updated_at', 'dispatch_id'])->limit($limit));
    }

    private function secretHash(string $value): string
    {
        $key = (string)$this->deployment->get('crypt/key');
        if (trim($key) === '') {
            throw new \RuntimeException('The store encryption key is missing.');
        }
        $key = preg_split('/\s+/', trim($key))[0];
        return hash_hmac('sha256', 'kramkit-cart-recovery-channel-v1:' . $value, $key);
    }
}
