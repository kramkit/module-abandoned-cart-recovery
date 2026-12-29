<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

use KramKit\AbandonedCartRecovery\Model\Catalog\Cart;
use KramKit\AbandonedCartRecovery\Model\Economics\Ledger;

class DeliveryGuard
{
    public function __construct(
        private readonly Repository $repo,
        private readonly Audience $audience,
        private readonly Rules $rules,
        private readonly QuietHours $quiet,
        private readonly Queue $queue,
        private readonly Ledger $ledger,
        private readonly Cart $catalog
    ) {
    }

    public function decision(int $storeId, int $customerId, string $deliveryKey): string
    {
        $context = $this->context($storeId, $customerId, $deliveryKey);
        if (!$context || !in_array($context['delivery']['status'], ['sending', 'relayed'], true)) {
            return 'suppress';
        }
        $row = $context['enrollment'];
        $campaign = $context['campaign'];
        $settings = $campaign['published'];
        $now = time();
        $info = $this->audience->base($this->audience->quote((int)$row['quote_id']), $campaign, $settings, $now, $row);
        if ($info['reason'] === 'stock') {
            $this->queue->close($deliveryKey, 'suppressed', ['sending', 'relayed'], 'stock');
            return 'suppress';
        }
        $step = $settings['steps'][$context['delivery']['step']];
        if ($info['reason'] !== 'eligible' || $info['quote']['quote_currency_code'] !== $row['currency']
            || !$this->rules->matches($step['conditions'], $info['quote'])
        ) {
            return 'suppress';
        }
        return $this->audience->due($info['quote'], $row, $step) > $now || $this->quiet->next($now, $storeId, $settings) > $now
            ? 'wait' : 'allow';
    }

    public function decisionForContent(int $storeId, int $customerId, string $deliveryKey, string $contentRevision): string
    {
        $decision = $this->decision($storeId, $customerId, $deliveryKey);
        if ($decision !== 'allow') {
            return $decision;
        }
        $context = $this->context($storeId, $customerId, $deliveryKey);
        if (!$context || $context['delivery']['status'] !== 'sending') {
            return 'suppress';
        }
        $summary = $this->catalog->summary((int)$context['enrollment']['quote_id'], $storeId);
        if (!$summary['allowed']) {
            $this->queue->close($deliveryKey, 'suppressed', ['sending'], 'stock');
            return 'suppress';
        }
        return hash_equals($summary['revision'], $contentRevision) ? 'allow' : 'wait';
    }

    /** Called only after authentication, signed-link and consent checks. */
    public function returned(int $storeId, int $customerId, string $deliveryKey): void
    {
        $this->repo->transaction(function () use ($storeId, $customerId, $deliveryKey): void {
            $context = $this->context($storeId, $customerId, $deliveryKey, false);
            if (!$context || $context['delivery']['status'] !== 'submitted') {
                return;
            }
            $row = $context['enrollment'];
            $db = $this->repo->db();
            $end = $db->fetchOne($db->select()->from($this->repo->native(Ledger::ASSIGNMENT), 'window_end')
                ->where('campaign_id = ?', $row['campaign_id'])->where('revision = ?', $row['revision'])
                ->where('quote_id = ?', $row['quote_id'])->where('customer_id = ?', $customerId)
                ->where('store_id = ?', $storeId));
            $now = Repository::utc();
            if (!$end || $end <= $now) {
                return;
            }
            $this->ledger->returned($storeId, (int)$row['campaign_id'], (int)$row['revision'],
                $customerId, (int)$row['quote_id']);
            $db->update($this->repo->table('delivery'), ['returned_at' => $now], [
                'delivery_key = ?' => $deliveryKey, 'status = ?' => 'submitted', 'returned_at IS NULL',
            ]);
        });
    }

    public function submitted(int $storeId, int $customerId, string $deliveryKey): void
    {
        $this->repo->transaction(function () use ($storeId, $customerId, $deliveryKey): void {
            $delivery = $this->repo->row('delivery', 'delivery_key', $deliveryKey, true);
            if (!$delivery || $delivery['status'] === 'submitted'
                || ($delivery['channel'] === 'email' && !in_array($delivery['status'], ['sending', 'unknown'], true))
            ) {
                return;
            }
            $row = $this->repo->row('enrollment', 'enrollment_id', (int)$delivery['enrollment_id'], true);
            if (!$row || (int)$row['store_id'] !== $storeId || (int)$row['customer_id'] !== $customerId) {
                return;
            }
            $this->ledger->submitted($storeId, (int)$row['campaign_id'], (int)$row['revision'], $customerId,
                (int)$row['quote_id'], (float)$delivery['cost']);
            $now = time();
            $this->repo->db()->update($this->repo->table('delivery'), ['status' => 'submitted',
                'updated_at' => Repository::utc($now)], ['delivery_key = ?' => $deliveryKey]);
            $campaign = $this->repo->get((int)$row['campaign_id']);
            if ($campaign && $campaign['state'] === 'published' && $campaign['revision'] === $row['revision']
                && $row['status'] === 'sending'
            ) {
                $settings = $campaign['published'];
                $this->queue->advance($row, $settings, $settings['steps'][$delivery['step']]['next'], $now);
            } elseif ($row['status'] === 'sending') {
                $this->queue->set((int)$row['enrollment_id'], 'revision');
            }
        });
    }

    public function closed(int $storeId, int $customerId, string $deliveryKey, string $status): void
    {
        if (!in_array($status, ['failed', 'suppressed', 'unknown'], true)) {
            throw new \InvalidArgumentException('Invalid terminal campaign delivery status.');
        }
        if ($this->context($storeId, $customerId, $deliveryKey, false)) {
            $this->queue->close($deliveryKey, $status);
        }
    }

    public function context(int $storeId, int $customerId, string $deliveryKey, bool $requireLive = true): ?array
    {
        $delivery = $this->repo->row('delivery', 'delivery_key', $deliveryKey);
        $row = $delivery ? $this->repo->row('enrollment', 'enrollment_id', (int)$delivery['enrollment_id']) : null;
        if (!$row || (int)$row['store_id'] !== $storeId || (int)$row['customer_id'] !== $customerId) {
            return null;
        }
        $campaign = $this->repo->get((int)$row['campaign_id']);
        if (!$campaign || ($requireLive && ($campaign['state'] !== 'published' || $campaign['revision'] !== $row['revision']))) {
            return null;
        }
        return ['delivery' => $delivery, 'enrollment' => $row, 'campaign' => $campaign];
    }
}
