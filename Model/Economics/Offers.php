<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Economics;

use KramKit\AbandonedCartRecovery\Model\Storage;
use Magento\Framework\App\ResourceConnection;

class Offers
{
    public const PREFIX = 'KKR-';
    public const OFFER = 'kramkit_acr_offer';
    public const BUDGET = 'kramkit_acr_budget';

    public function __construct(
        private readonly Storage $storage,
        private readonly ResourceConnection $resources
    ) {
    }

    public function atomic(callable $operation): mixed
    {
        $db = $this->storage->db();
        $outer = $db->getTransactionLevel() > 0;
        if (!$outer) {
            $db->beginTransaction();
        }
        try {
            $result = $operation();
            if (!$outer) {
                $db->commit();
            }
            return $result;
        } catch (\Throwable $error) {
            if (!$outer) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    /** A locking read is required even when the enrollment started a transaction earlier. */
    public function lockBudget(int $storeId, string $currency): array
    {
        $db = $this->storage->db();
        $budget = $this->table(self::BUDGET);
        $db->insertOnDuplicate($budget, ['store_id' => $storeId, 'currency' => $currency], ['currency']);
        $key = ['store_id = ?' => $storeId, 'currency = ?' => $currency];
        $balance = $db->fetchRow($db->select()->from($budget)->where('store_id = ?', $storeId)
            ->where('currency = ?', $currency)->forUpdate(true));

        $offers = $this->table(self::OFFER);
        $expired = $db->fetchPairs($db->select()->from($offers, ['offer_id', 'amount_cents'])
            ->where('store_id = ?', $storeId)->where('currency = ?', $currency)
            ->where('status = ?', 'reserved')->where('expires_at <= UTC_TIMESTAMP()')->forUpdate(true));
        if ($expired) {
            $balance['reserved_cents'] = (int)$balance['reserved_cents'] - array_sum($expired);
            $db->update($budget, ['reserved_cents' => $balance['reserved_cents']], $key);
            $db->update($offers, ['status' => 'expired'], ['offer_id IN (?)' => array_keys($expired)]);
        }
        return $balance;
    }

    public function insert(array $data, array $balance): void
    {
        $db = $this->storage->db();
        $db->insert($this->table(self::OFFER), $data);
        $db->update($this->table(self::BUDGET), [
            'reserved_cents' => (int)$balance['reserved_cents'] + (int)$data['amount_cents']
        ], ['store_id = ?' => $data['store_id'], 'currency = ?' => $data['currency']]);
    }

    public function claim(array $offer, array $balance): void
    {
        $db = $this->storage->db();
        $updated = $db->update($this->table(self::OFFER), [
            'status' => 'claimed',
            'claimed_at' => gmdate('Y-m-d H:i:s')
        ], ['offer_id = ?' => $offer['offer_id'], 'status = ?' => 'reserved', 'expires_at > UTC_TIMESTAMP()']);
        if ($updated !== 1) {
            throw new \Magento\Framework\Exception\LocalizedException(__('This recovery coupon is unavailable.'));
        }
        $db->update($this->table(self::BUDGET), [
            'reserved_cents' => (int)$balance['reserved_cents'] - (int)$offer['amount_cents'],
            'claimed_cents' => (int)$balance['claimed_cents'] + (int)$offer['amount_cents']
        ], ['store_id = ?' => $offer['store_id'], 'currency = ?' => $offer['currency']]);
    }

    /** Match Magento's own coupon lookup, including its database collation. */
    public function resolve(string $code): ?array
    {
        if ($code === '') {
            return null;
        }
        $db = $this->storage->db();
        $row = $db->fetchRow($db->select()
            ->from(['c' => $this->table('salesrule_coupon')], ['native_code' => 'code'])
            ->joinLeft(['o' => $this->table(self::OFFER)], 'o.coupon_id = c.coupon_id')
            ->where('c.code = ?', $code));
        if (!empty($row['offer_id'])) {
            return $row;
        }
        return preg_match('/\AKKR-[A-F0-9]{32}\z/iD', $row['native_code'] ?? $code) ? [] : null;
    }

    public function assignment(int $assignmentId): ?array
    {
        return $this->read('assignment_id', $assignmentId);
    }

    public function lock(int $offerId): ?array
    {
        return $this->read('offer_id', $offerId);
    }

    private function read(string $column, int $id): ?array
    {
        $db = $this->storage->db();
        return $db->fetchRow($db->select()->from($this->table(self::OFFER))
            ->where($column . ' = ?', $id)->forUpdate(true)) ?: null;
    }

    private function table(string $name): string
    {
        return $this->resources->getTableName($name);
    }
}
