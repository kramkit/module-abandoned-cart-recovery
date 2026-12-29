<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

use KramKit\AbandonedCartRecovery\Model\Channel\Gateway;
use KramKit\AbandonedCartRecovery\Model\Economics\Incentives;
use KramKit\AbandonedCartRecovery\Model\Economics\Ledger;

class Queue
{
    public function __construct(
        private readonly Repository $repo,
        private readonly Audience $audience,
        private readonly QuietHours $quiet,
        private readonly Gateway $gateway,
        private readonly Ledger $ledger,
        private readonly Incentives $incentives
    ) {
    }

    public function enroll(array $campaign, int $quoteId, int $now): void
    {
        $initial = $this->audience->base($this->audience->quote($quoteId), $campaign, $campaign['published'], $now);
        if ($initial['reason'] !== 'eligible' || !$this->readyToEnroll($initial, $campaign, $now)) {
            return;
        }
        $key = $initial['consent']['recipient_key'];
        $this->repo->transaction(function () use ($campaign, $quoteId, $now, $key): void {
            $this->audience->lockQuote($quoteId);
            $current = $this->repo->get((int)$campaign['campaign_id'], true);
            if (!$current || $current['state'] !== 'published' || $current['revision'] !== $campaign['revision']) {
                return;
            }
            $this->repo->lockRecipient($key);
            $settings = $current['published'];
            $info = $this->audience->base($this->audience->quote($quoteId), $current, $settings, $now);
            if ($info['reason'] !== 'eligible' || !$this->readyToEnroll($info, $current, $now)
                || !hash_equals($key, $info['consent']['recipient_key'])
                || $this->repo->row('enrollment', 'quote_id', $quoteId)
            ) {
                return;
            }
            $db = $this->repo->db();
            $active = $db->fetchOne($db->select()->from(['e' => $this->repo->table('enrollment')], 'enrollment_id')
                ->join(['a' => $this->repo->native(Ledger::ASSIGNMENT)],
                    'a.campaign_id = e.campaign_id AND a.revision = e.revision AND a.quote_id = e.quote_id', [])
                ->where('e.recipient_key = ?', $key)->where('a.window_end > ?', Repository::utc($now))->limit(1));
            if ($active) {
                return;
            }
            $quote = $info['quote'];
            $storeId = (int)$quote['store_id'];
            $customerId = (int)$quote['customer_id'];
            $index = $this->audience->firstMatchingIndex($quote, $settings);
            if ($index === null || !$this->gateway->allows($storeId, $customerId, $settings['steps'][$index]['channel'])) {
                return;
            }
            $assignment = $this->ledger->assign($storeId, (int)$current['campaign_id'], (int)$current['revision'],
                $customerId, $quoteId, $settings['holdout_percent'], $settings['window_days']);
            if (!in_array($assignment, ['control', 'treatment'], true)) {
                return;
            }
            $db->insert($this->repo->table('enrollment'), [
                'campaign_id' => $current['campaign_id'], 'revision' => $current['revision'], 'store_id' => $storeId,
                'customer_id' => $customerId, 'quote_id' => $quoteId, 'recipient_key' => $key,
                'consent_revision' => $info['consent']['revision'], 'step' => $index,
                'currency' => $quote['quote_currency_code'], 'status' => $assignment === 'control' ? 'control' : 'pending',
                'due_at' => Repository::utc($now), 'enrolled_at' => Repository::utc($now),
                'updated_at' => Repository::utc($now),
            ]);
        });
    }

    public function due(int $now, int $limit): array
    {
        $db = $this->repo->db();
        return $db->fetchCol($db->select()->from($this->repo->table('enrollment'), 'enrollment_id')
            ->where('status = ?', 'pending')->where('due_at <= ?', Repository::utc($now))
            ->order(['due_at ASC', 'enrollment_id ASC'])->limit($limit));
    }

    public function claim(int $id, int $now): ?array
    {
        $previous = $this->repo->row('enrollment', 'enrollment_id', $id);
        if (!$previous || $previous['status'] !== 'pending') {
            return null;
        }
        return $this->repo->transaction(function () use ($previous, $id, $now): ?array {
            $this->audience->lockQuote((int)$previous['quote_id']);
            $campaign = $this->repo->get((int)$previous['campaign_id'], true);
            $this->repo->lockRecipient($previous['recipient_key']);
            $row = $this->repo->row('enrollment', 'enrollment_id', $id, true);
            if (!$row || $row['status'] !== 'pending' || $row['due_at'] > Repository::utc($now)) {
                return null;
            }
            if (!$campaign || $campaign['state'] !== 'published' || $campaign['revision'] !== $row['revision']) {
                $this->set($id, 'revision');
                return null;
            }
            $settings = $campaign['published'];
            $info = $this->audience->base($this->audience->quote((int)$row['quote_id']), $campaign, $settings, $now, $row);
            if ($info['reason'] !== 'eligible') {
                $this->set($id, $info['reason']);
                return null;
            }
            $quote = $info['quote'];
            if ($quote['quote_currency_code'] !== $row['currency']) {
                $this->set($id, 'currency');
                return null;
            }
            $store = (int)$row['store_id'];
            $customer = (int)$row['customer_id'];
            $index = $this->audience->firstMatchingIndex($quote, $settings, (int)$row['step']);
            if ($index === null) {
                $this->set($id, 'complete');
                return null;
            }
            $step = $settings['steps'][$index];
            $db = $this->repo->db();
            $last = $db->fetchOne($db->select()->from($this->repo->table('delivery'), 'updated_at')
                ->where('enrollment_id = ?', $id)->where('status = ?', 'submitted')->order('step DESC')->limit(1));
            $anchor = strtotime(($last ?: $info['consent']['changed_at']) . ' UTC');
            $due = max($this->audience->due($quote, $row, $step), $anchor + $step['delay_minutes'] * 60);
            if ($due > $now) {
                $this->set($id, 'pending', ['due_at' => Repository::utc(min($this->audience->expiry($row, $settings), $due))]);
                return null;
            }
            $row['step'] = $index;
            if (!$this->gateway->allows($store, $customer, $step['channel'])) {
                $this->set($id, 'channel');
                return null;
            }
            $next = max($this->audience->frequency($now, $row['recipient_key']), $this->quiet->next($now, $store, $settings));
            if ($next > $now) {
                $expiry = $this->audience->expiry($row, $settings);
                $this->set($id, 'pending', ['due_at' => Repository::utc(min($expiry, $next))]);
                return null;
            }
            $coupon = !$last || $step['rule_id'] === 0 ? null : $this->incentives->issue(
                $store, (int)$row['campaign_id'], (int)$row['revision'], $customer, (int)$row['quote_id'], $step['rule_id']
            );
            $variant = null;
            if ($step['channel'] === 'email' && ($step['template_b'] ?? '') !== '') {
                // The same recipient keeps the same arm across retries for this revision and step.
                $variant = TemplateTest::arm($row['recipient_key'], (int)$row['campaign_id'], (int)$row['revision'], $index);
                if ($variant === 'B') {
                    $step['template'] = $step['template_b'];
                }
            }
            $key = bin2hex(random_bytes(32));
            $this->repo->db()->insert($this->repo->table('delivery'), [
                'delivery_key' => $key, 'enrollment_id' => $id, 'campaign_id' => $row['campaign_id'],
                'recipient_key' => $row['recipient_key'], 'step' => $row['step'], 'channel' => $step['channel'],
                'status' => 'sending', 'variant' => $variant, 'cost' => $step['cost'], 'claimed_at' => Repository::utc($now),
                'updated_at' => Repository::utc($now),
            ]);
            $this->set($id, 'sending', ['step' => $index]);
            return ['key' => $key, 'row' => $row, 'settings' => $settings, 'step' => $step, 'coupon' => $coupon,
                'email' => $info['email']];
        });
    }

    public function advance(array $row, array $settings, int $target, int $now): void
    {
        $id = (int)$row['enrollment_id'];
        if ($target < 0) {
            $this->set($id, 'complete');
            return;
        }
        // Wake for the earliest possible branch. Claim checks the selected delay against the last handoff.
        $delay = $settings['steps'][$target]['delay_minutes'];
        for ($i = $target; $i >= 0; $i = $settings['steps'][$i]['otherwise']) {
            $delay = min($delay, $settings['steps'][$i]['delay_minutes']);
        }
        $this->set($id, 'pending', [
            'step' => $target,
            'due_at' => Repository::utc(min(
                $this->audience->expiry($row, $settings),
                $now + $delay * 60
            )),
        ]);
    }

    public function set(int $id, string $status, array $fields = []): void
    {
        $this->repo->db()->update($this->repo->table('enrollment'), $fields + [
            'status' => $status, 'updated_at' => Repository::utc(),
        ], ['enrollment_id = ?' => $id]);
    }

    public function sweep(int $now): void
    {
        $db = $this->repo->db();
        $stale = $db->fetchCol($db->select()->from($this->repo->table('delivery'), 'delivery_key')
            ->where('status = ?', 'sending')->where('updated_at < ?', Repository::utc($now - 1800))->limit(100));
        foreach ($stale as $key) {
            $this->close($key, 'unknown', ['sending']);
        }
        $relayed = $db->fetchCol($db->select()->from($this->repo->table('delivery'), 'delivery_key')
            ->where('status = ?', 'relayed')->where('updated_at < ?', Repository::utc($now - 3 * 86400))->limit(100));
        foreach ($relayed as $key) {
            $this->close($key, 'unknown', ['relayed']);
        }
        $cutoff = Repository::utc($now - 60 * 86400);
        $expired = $db->fetchCol($db->select()->from($this->repo->table('delivery'), 'delivery_key')
            ->where('updated_at < ?', $cutoff)->order('updated_at')->limit(500));
        if ($expired) {
            $db->delete($this->repo->table('delivery'), ['delivery_key IN (?)' => $expired, 'updated_at < ?' => $cutoff]);
        }
        // Retain the per-quote series marker for a quote's lifetime.
        $old = $db->fetchCol($db->select()->from(['e' => $this->repo->table('enrollment')], 'enrollment_id')
            ->joinLeft(['q' => $this->repo->native('quote')], 'q.entity_id = e.quote_id', [])
            ->where('q.entity_id IS NULL')->where('e.updated_at < ?', Repository::utc($now - 60 * 86400))
            ->limit(100));
        if ($old) {
            $db->delete($this->repo->table('enrollment'), ['enrollment_id IN (?)' => $old]);
        }
    }

    /** Only the preparing worker may release a claim before the transport was invoked. */
    public function deferUnsent(string $key): void
    {
        $this->repo->transaction(function () use ($key): void {
            $delivery = $this->repo->row('delivery', 'delivery_key', $key, true);
            if (!$delivery || $delivery['status'] !== 'sending') {
                return;
            }
            $id = (int)$delivery['enrollment_id'];
            $row = $this->repo->row('enrollment', 'enrollment_id', $id, true);
            if (!$row || $row['status'] !== 'sending' || (int)$row['step'] !== (int)$delivery['step']) {
                return;
            }
            $this->repo->db()->delete($this->repo->table('delivery'), ['delivery_key = ?' => $key]);
            $this->set($id, 'pending', ['due_at' => Repository::utc(time() + 60)]);
        });
    }

    public function close(
        string $key,
        string $status,
        array $from = ['sending', 'relayed'],
        ?string $enrollmentStatus = null
    ): void {
        $this->repo->transaction(function () use ($key, $status, $from, $enrollmentStatus): void {
            $db = $this->repo->db();
            $delivery = $this->repo->row('delivery', 'delivery_key', $key, true);
            if (!$delivery || !in_array($delivery['status'], $from, true)) {
                return;
            }
            $db->update($this->repo->table('delivery'), ['status' => $status, 'updated_at' => Repository::utc()],
                ['delivery_key = ?' => $key]);
            if ($status !== 'relayed') {
                $this->set((int)$delivery['enrollment_id'], $enrollmentStatus ?? $status);
            }
        });
    }

    private function readyToEnroll(array $info, array $campaign, int $now): bool
    {
        $anchor = max(strtotime($info['quote']['updated_at'] . ' UTC'), strtotime($info['consent']['changed_at'] . ' UTC'));
        $index = $this->audience->firstMatchingIndex($info['quote'], $campaign['published']);
        return $index !== null && preg_match('/^[A-Z]{3}$/D', (string)$info['quote']['quote_currency_code'])
            && $anchor > strtotime($campaign['started_at'] . ' UTC')
            && $anchor + $campaign['published']['steps'][$index]['delay_minutes'] * 60 <= $now;
    }
}
