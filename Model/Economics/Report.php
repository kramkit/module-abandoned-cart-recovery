<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Economics;

use KramKit\AbandonedCartRecovery\Model\Storage;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order\Creditmemo;

class Report
{
    private const PAGE_SIZE = 250;

    public function __construct(
        private readonly Storage $storage,
        private readonly ResourceConnection $resources,
        private readonly Revenue $revenue,
        private readonly Settings $settings
    ) {
    }

    public function revisions(int $storeId, int $campaignId): array
    {
        $db = $this->storage->db();
        return array_map('intval', $db->fetchCol($db->select()
            ->distinct()->from($this->table(Ledger::DESIGN), 'revision')
            ->where('store_id = ?', $storeId)->where('campaign_id = ?', $campaignId)->order('revision DESC')));
    }

    public function budgets(int $storeId): array
    {
        $db = $this->storage->db();
        $active = $db->select()->from($this->table(Offers::OFFER), new \Zend_Db_Expr('SUM(amount_cents)'))
            ->where('store_id = b.store_id')->where('currency = b.currency')
            ->where('status = ?', 'reserved')->where('expires_at > UTC_TIMESTAMP()');
        return [
            'configured' => $this->settings->budgetCents($storeId) / 100,
            'balances' => $db->fetchAll($db->select()->from(['b' => $this->table(Offers::BUDGET)], [
                'currency', 'claimed_cents', 'active_cents' => new \Zend_Db_Expr('COALESCE((' . $active . '), 0)')
            ])->where('b.store_id = ?', $storeId)->order('b.currency'))
        ];
    }

    public function read(int $storeId, int $campaignId, int $revision): array
    {
        $db = $this->storage->db();
        $designs = $db->fetchAssoc($db->select()->from($this->table(Ledger::DESIGN),
            ['currency', 'window_days', 'holdout_percent', 'minimum_improvement'])
            ->where('store_id = ?', $storeId)->where('campaign_id = ?', $campaignId)->where('revision = ?', $revision)
            ->order('currency'));
        foreach ($designs as &$design) {
            $design['arms'] = array_fill_keys(['control', 'treatment', 'no_offer', 'offer'], $this->emptyArm());
            foreach ($design['arms'] as &$arm) {
                $arm['sample'] = new Sample();
            }
            unset($arm);
            $design['other_currency_orders'] = 0;
        }
        unset($design);

        $now = gmdate('Y-m-d H:i:s');
        $cursor = 0;
        do {
            $recipients = $this->page($storeId, $campaignId, $revision, $cursor);
            if (!$recipients) {
                break;
            }
            $cursor = (int)array_key_last($recipients);
            $orders = $this->orders(array_keys($recipients), $now);
            $ids = array_column($orders, 'entity_id');
            $items = $ids ? $this->items($ids) : [];
            $refunds = $ids ? $this->refunds($ids) : [];
            $byRecipient = [];
            foreach ($orders as $order) {
                $byRecipient[(int)$order['assignment_id']][] = $order;
            }
            foreach ($recipients as $id => $recipient) {
                $design = &$designs[$recipient['currency']];
                $outcome = $this->outcome($recipient, $byRecipient[$id] ?? [], $items, $refunds);
                $design['other_currency_orders'] += $outcome['other_currency_orders'];
                $mature = $recipient['window_end'] <= $now;
                $this->record($design['arms'][$recipient['arm']], $recipient, $outcome, $mature);
                if ($recipient['offer_arm']) {
                    $this->record($design['arms'][$recipient['offer_arm']], $recipient, $outcome, $mature);
                }
                unset($design);
            }
        } while (count($recipients) === self::PAGE_SIZE);

        foreach ($designs as &$design) {
            $arms = &$design['arms'];
            $target = (float)$design['minimum_improvement'];
            $design['contact_effect'] = $arms['treatment']['sample']->compare($arms['control']['sample'], $target);
            $design['incentive_effect'] = $arms['offer']['sample']->compare($arms['no_offer']['sample'], $target);
            foreach ($arms as &$arm) {
                unset($arm['sample']);
            }
            unset($arm, $arms);
        }
        unset($design);
        return $designs;
    }

    private function emptyArm(): array
    {
        return [
            'assigned' => 0, 'mature' => 0, 'submitted' => 0, 'verified_returns' => 0, 'orders' => 0,
            'orders_after_contact' => 0, 'orders_after_return' => 0, 'orders_with_coupon' => 0, 'revenue' => 0.0,
            'discount' => 0.0, 'cost' => 0.0, 'contact_cost' => 0.0, 'retained_lines' => 0, 'covered_lines' => 0
        ];
    }

    private function page(int $storeId, int $campaignId, int $revision, int $cursor): array
    {
        $db = $this->storage->db();
        return $db->fetchAssoc($db->select()->from($this->table(Ledger::ASSIGNMENT))
            ->where('store_id = ?', $storeId)->where('campaign_id = ?', $campaignId)->where('revision = ?', $revision)
            ->where('assignment_id > ?', $cursor)->order('assignment_id')->limit(self::PAGE_SIZE));
    }

    private function orders(array $assignmentIds, string $now): array
    {
        $db = $this->storage->db();
        return $db->fetchAll($db->select()->from(['a' => $this->table(Ledger::ASSIGNMENT)], ['assignment_id'])
            ->joinInner(['o' => $this->table('sales_order')],
                'o.customer_id = a.customer_id AND o.store_id = a.store_id'
                . ' AND o.created_at >= a.assigned_at AND o.created_at < a.window_end',
                ['entity_id', 'created_at', 'state', 'order_currency_code', 'base_currency_code',
                    'base_to_order_rate', 'coupon_code'])
            ->where('a.assignment_id IN (?)', $assignmentIds)->where('o.state <> ?', 'canceled')
            ->where('o.created_at <= ?', $now));
    }

    private function items(array $ids): array
    {
        $db = $this->storage->db();
        $items = [];
        $rows = $db->query($db->select()->from($this->table('sales_order_item'), [
            'item_id', 'order_id', 'parent_item_id', 'product_type', 'row_total', 'qty_ordered', 'qty_canceled',
            'base_cost', 'discount_amount', 'discount_tax_compensation_amount'
        ])->where('order_id IN (?)', $ids));
        while ($item = $rows->fetch()) {
            $items[(int)$item['order_id']][] = $item;
        }
        return $items;
    }

    private function refunds(array $ids): array
    {
        $db = $this->storage->db();
        return $db->fetchAssoc($db->select()->from(['c' => $this->table('sales_creditmemo')], [])
            ->joinInner(['i' => $this->table('sales_creditmemo_item')], 'i.parent_id = c.entity_id', [
                'order_item_id',
                'net' => new \Zend_Db_Expr('SUM(i.row_total - COALESCE(i.discount_amount, 0)'
                    . ' + COALESCE(i.discount_tax_compensation_amount, 0))'),
                'discount' => new \Zend_Db_Expr('SUM(COALESCE(i.discount_amount, 0))'),
                'quantity' => new \Zend_Db_Expr('SUM(i.qty)')
            ])->where('c.order_id IN (?)', $ids)->where('c.state = ?', Creditmemo::STATE_REFUNDED)
            ->group('i.order_item_id'));
    }

    private function outcome(array $recipient, array $orders, array $items, array $refunds): array
    {
        $outcome = array_fill_keys(['orders', 'orders_after_contact', 'orders_after_return', 'orders_with_coupon',
            'other_currency_orders', 'revenue', 'discount', 'cost', 'retained_lines', 'covered_lines'], 0);
        foreach ($orders as $order) {
            if ($order['order_currency_code'] !== $recipient['currency']) {
                ++$outcome['other_currency_orders'];
                continue;
            }
            ++$outcome['orders'];
            $id = (int)$order['entity_id'];
            foreach ($this->revenue->order($order, $items[$id] ?? [], $refunds) as $key => $value) {
                $outcome[$key] += $value;
            }
            // Unknown order lines must never be recorded as a known zero contribution.
            if (empty($items[$id])) {
                ++$outcome['retained_lines'];
            }
            if ($recipient['first_submission_at'] && $order['created_at'] >= $recipient['first_submission_at']) {
                ++$outcome['orders_after_contact'];
            }
            if ($recipient['first_return_at'] && $order['created_at'] >= $recipient['first_return_at']) {
                ++$outcome['orders_after_return'];
            }
            if (str_starts_with(strtoupper((string)$order['coupon_code']), Offers::PREFIX)) {
                ++$outcome['orders_with_coupon'];
            }
        }
        return $outcome;
    }

    private function record(array &$arm, array $recipient, array $outcome, bool $mature): void
    {
        ++$arm['assigned'];
        $arm['verified_returns'] += (int)($recipient['first_return_at'] !== null);
        $arm['submitted'] += (int)$recipient['submission_count'];
        $arm['contact_cost'] += (float)$recipient['contact_cost'];
        unset($outcome['other_currency_orders']);
        foreach ($outcome as $metric => $value) {
            $arm[$metric] += $value;
        }
        if ($mature) {
            ++$arm['mature'];
            $arm['sample']->add($outcome['retained_lines'] === $outcome['covered_lines']
                ? (float)$outcome['revenue'] - (float)$outcome['cost'] - (float)$recipient['contact_cost']
                : null);
        }
    }

    private function table(string $name): string
    {
        return $this->resources->getTableName($name);
    }
}
