<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Operations;

use KramKit\AbandonedCartRecovery\Model\Storage;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Store\Model\StoreManagerInterface;

class Cohorts
{
    private const COUNTS = ['assigned', 'submitted', 'returned', 'ordered', 'complete'];

    public function __construct(
        private readonly Storage $storage,
        private readonly ResourceConnection $resources,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function read(int $storeId, array $range, int $now): array
    {
        [$from, $until] = array_map(static fn (int $value): string => gmdate('Y-m-d H:i:s', $value), $range);
        $db = $this->storage->db();
        $current = $db->quote(gmdate('Y-m-d H:i:s', $now));
        $submitted = 'a.first_submission_at >= a.assigned_at AND a.first_submission_at < a.window_end'
            . ' AND a.first_submission_at <= ' . $current;
        $returned = $submitted . ' AND a.first_return_at >= a.first_submission_at'
            . ' AND a.first_return_at < a.window_end AND a.first_return_at <= ' . $current;
        $order = $db->select()->from(['o' => $this->resources->getTableName('sales_order')], 'entity_id')
            ->where('o.customer_id = a.customer_id AND o.store_id = a.store_id AND o.order_currency_code = a.currency')
            ->where('o.created_at >= a.first_return_at AND o.created_at < a.window_end')
            ->where('o.created_at <= ' . $current)->where('o.state <> ?', 'canceled');
        $query = $db->select()->from(['a' => $this->resources->getTableName('kramkit_acr_assignment')], [
            'currency',
            'assigned' => new Expression('COUNT(*)'),
            'submitted' => new Expression('COUNT(CASE WHEN ' . $submitted . ' THEN 1 END)'),
            'returned' => new Expression('COUNT(CASE WHEN ' . $returned . ' THEN 1 END)'),
            'ordered' => new Expression('COUNT(CASE WHEN ' . $returned . ' AND EXISTS (' . $order . ') THEN 1 END)'),
            'complete' => new Expression('COUNT(CASE WHEN a.window_end <= ' . $current . ' THEN 1 END)')
        ])->where('a.store_id = ?', $storeId)->where('a.assigned_at >= ?', $from)
            ->where('a.assigned_at < ?', $until)->where('a.assigned_at <= ' . $current)->group('a.currency');
        $result = [];
        $store = $this->stores->getStore($storeId);
        foreach (array_unique([$store->getBaseCurrencyCode(), ...$store->getAvailableCurrencyCodes()]) as $currency) {
            if (preg_match('/\A[A-Z]{3}\z/D', $currency)) {
                $result[$currency] = array_fill_keys(self::COUNTS, 0);
            }
        }
        foreach ($db->fetchAll($query) as $row) {
            if (preg_match('/\A[A-Z]{3}\z/D', $row['currency'])) {
                $result[$row['currency']] = array_map('intval', array_intersect_key($row, array_flip(self::COUNTS)));
            }
        }
        ksort($result);
        return $result;
    }
}
