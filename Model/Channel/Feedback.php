<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

class Feedback
{
    public function __construct(
        private readonly Registry $registry,
        private readonly Settings $settings,
        private readonly OptionalModules $optional
    ) {
    }

    public function receive(int $store, string $timestamp, string $signature, string $body): int
    {
        if ($store < 1 || !Protocol::authentic($this->settings->feedbackSecret($store), $timestamp, $signature, $body, time())) {
            return 401;
        }
        $payload = json_decode($body, true, 4);
        if (!is_array($payload) || count($payload) !== 4 || ($payload['store_id'] ?? null) !== $store
            || !is_string($payload['dispatch_id'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $payload['dispatch_id'])
            || !is_string($payload['event_id'] ?? null) || !preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/D', $payload['event_id'])
            || !in_array($payload['status'] ?? null, ['delivered', 'hard_bounce', 'opt_out', 'suppressed', 'failed'], true)
        ) {
            return 400;
        }
        $job = $this->registry->job($payload['dispatch_id']);
        if (!$job || $job['provider'] !== 'relay' || (int)$job['store_id'] !== $store || !(int)$job['attempts']) {
            return 404;
        }
        $customer = (int)$job['customer_id'];
        [$code, $changed] = $this->registry->locked($customer, function (bool $exists) use (
            $store,
            $payload,
            $body,
            $customer
        ): array {
            $job = $this->registry->job($payload['dispatch_id'], true);
            if (!$exists || !$job || $job['provider'] !== 'relay') {
                return [404, null];
            }
            $seen = $this->receipt($store, $payload, $body);
            if (!$seen) {
                return [409, null];
            }
            return [204, $this->apply($job, $customer, $payload['status'])];
        });
        if ($changed !== null) {
            $this->optional->publish($store, $job['channel'], $changed);
        }
        return $code;
    }

    private function receipt(int $store, array $payload, string $body): bool
    {
        $eventId = hash('sha256', $payload['event_id']);
        $bodyKey = hash('sha256', $body);
        $db = $this->registry->db();
        $table = $this->registry->table('feedback');
        $db->insertOnDuplicate($table, [
            'store_id' => $store, 'event_id' => $eventId,
            'dispatch_id' => $payload['dispatch_id'], 'body_key' => $bodyKey
        ], ['event_id']);
        $saved = $db->fetchOne($db->select()->from($table, 'body_key')
            ->where('store_id = ?', $store)->where('event_id = ?', $eventId)->forUpdate(true));
        return is_string($saved) && hash_equals($saved, $bodyKey);
    }

    private function apply(array $job, int $customer, string $status): ?string
    {
        $channel = $job['channel'];
        $from = $job['status'];
        if (in_array($status, ['hard_bounce', 'opt_out', 'suppressed'], true)) {
            $this->registry->block($job['endpoint_key'], $status);
            $where = ['customer_id = ?' => $customer, 'channel = ?' => $channel];
            if ($status === 'opt_out') {
                $this->registry->block($this->registry->accountKey($customer, $channel), $status);
            } else {
                $where['endpoint_key = ?'] = $job['endpoint_key'];
            }
            $this->registry->db()->delete($this->registry->table('permission'), $where);
        }
        $state = match ($status) {
            'hard_bounce' => 'bounced',
            'opt_out' => 'opted_out',
            'failed' => 'dead',
            default => $status
        };
        $rank = ['queued' => 0, 'sending' => 1, 'unknown' => 1, 'submitted' => 1, 'dead' => 2,
            'delivered' => 3, 'suppressed' => 4, 'bounced' => 5, 'opted_out' => 6];
        $accepted = in_array($status, ['delivered', 'hard_bounce'], true);
        if (($rank[$state] ?? 0) <= ($rank[$from] ?? 0)) {
            if ($accepted) {
                $this->registry->db()->update(
                    $this->registry->table('job'),
                    ['accounting' => Accounting::accepted()],
                    ['dispatch_id = ?' => $job['dispatch_id']]
                );
            }
            return null;
        }
        if (!$this->registry->changeJob($job['dispatch_id'], $from, [
            'status' => $state, 'reason' => 'provider_' . $status, 'payload' => null, 'reviewed_at' => null,
            'accounting' => $accepted ? Accounting::accepted() : Accounting::terminal()
        ])) {
            return null;
        }
        return $state;
    }
}
