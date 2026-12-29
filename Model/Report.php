<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model;

use Magento\Framework\DB\Sql\Expression;
use Magento\Store\Model\StoreManagerInterface;

class Report
{
    public const LIMIT = 500;

    public function __construct(
        private readonly Storage $storage,
        private readonly Config $config,
        private readonly Policy $policy,
        private readonly Guest\Records $guests,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /** The public result deliberately contains no row-level identifiers or contact information. */
    public function read(int $store): array
    {
        if ($store < 1 || !$this->stores->getStore($store)->getIsActive()) {
            throw new \InvalidArgumentException('Select an active store view.');
        }
        $db = $this->storage->db();
        $table = $this->storage->table();
        $now = time();
        $mode = $this->config->mode($store);
        $delay = $this->config->delayMinutes($store);
        $carts = $db->fetchAll($this->storage->carts()
            ->where('q.store_id = ?', $store)->where('q.is_active = 1')
            ->order(['q.updated_at DESC', 'q.entity_id DESC'])->limit(self::LIMIT));
        $requests = $carts ? $db->fetchAssoc($db->select()->from($table)
            ->where('store_id = ?', $store)->where('quote_id IN (?)', array_column($carts, 'entity_id'))) : [];
        $reasons = [];
        $thresholds = array_unique(array_filter([15, 60, 240, 1440, $delay]));
        sort($thresholds);
        $idle = array_fill_keys($thresholds, ['carts' => 0, 'pending' => 0]);
        foreach ($carts as $cart) {
            $row = $requests[$cart['entity_id']] ?? null;
            $reason = $this->policy->decision($cart, $row, $mode, $delay, $now);
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            // Only quote inactivity is simulated. Neither permission nor the actual queue time changes.
            if ($this->policy->exclusion($cart) !== null) {
                continue;
            }
            $age = $now - strtotime($cart['updated_at'] . ' UTC');
            foreach ($thresholds as $minutes) {
                if ($age < $minutes * 60) {
                    break;
                }
                ++$idle[$minutes]['carts'];
                if ($row && $row['status'] === 'pending' && (int)$row['customer_id'] === (int)$cart['customer_id']
                    && in_array($reason, ['ready', 'waiting', 'preview'], true)) {
                    ++$idle[$minutes]['pending'];
                }
            }
        }
        arsort($reasons);
        $totals = $db->fetchPairs($db->select()->from($table, ['status', new Expression('COUNT(*)')])
            ->where('store_id = ?', $store)->group('status')->order('status'));
        $guestTotals = $db->fetchPairs($db->select()->from($this->guests->table(), ['status', new Expression('COUNT(*)')])
            ->where('store_id = ?', $store)->group('status')->order('status'));
        return [
            'store_id' => $store,
            'mode' => ['off', 'preview', 'live'][$mode],
            'delay_minutes' => $delay,
            'sample_limit' => self::LIMIT,
            'active_carts_sampled' => count($carts),
            'idle_by_minutes' => $idle,
            'decisions' => $reasons,
            'requests' => array_map('intval', $totals),
            'guest_requests' => array_map('intval', $guestTotals)
        ];
    }
}
