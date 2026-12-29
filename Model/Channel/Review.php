<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

class Review
{
    private const REVIEWABLE = ['dead', 'unknown', 'bounced'];

    public function __construct(private readonly Registry $registry)
    {
    }

    public function rows(int $store, bool $reviewed): array
    {
        return $this->registry->db()->fetchAll($this->registry->db()->select()->from($this->registry->table('job'), [
            'dispatch_id', 'channel', 'provider', 'purpose', 'status', 'reason', 'attempts', 'updated_at', 'reviewed_at'
        ])->where('store_id = ?', $store)->where('status IN (?)', self::REVIEWABLE)
            ->where($reviewed ? 'reviewed_at IS NOT NULL' : 'reviewed_at IS NULL')
            ->order(['updated_at DESC', 'dispatch_id ASC'])->limit(100));
    }

    public function acknowledge(int $store, string $id): bool
    {
        return $store > 0 && preg_match('/\A[a-f0-9]{64}\z/D', $id)
            && $this->registry->db()->update(
                $this->registry->table('job'),
                ['reviewed_at' => gmdate('Y-m-d H:i:s')],
                [
                    'store_id = ?' => $store, 'dispatch_id = ?' => $id, 'status IN (?)' => self::REVIEWABLE,
                    'reviewed_at IS NULL'
                ]
            ) === 1;
    }
}
