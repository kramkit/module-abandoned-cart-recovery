<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model;

use KramKit\AbandonedCartRecovery\Model\Channel\Gateway;
use Psr\Log\LoggerInterface;

class Processor
{
    public function __construct(
        private readonly Storage $storage,
        private readonly Policy $policy,
        private readonly Config $config,
        private readonly Mailer $mailer,
        private readonly Gateway $gateway,
        private readonly LoggerInterface $logger
    ) {
    }

    public function process(int $id): void
    {
        $candidate = $this->check($id);
        if (!$candidate) {
            return;
        }
        $claimed = false;
        try {
            $this->mailer->send(
                (int)$candidate['store_id'],
                $candidate['email'],
                function () use ($id, $candidate, &$claimed): bool {
                    $claimed = (bool)$this->check($id, $candidate);
                    return $claimed;
                }
            );
            if ($claimed) {
                $this->storage->transition($id, 'sending', 'submitted');
            }
        } catch (\Throwable $error) {
            if ($claimed) {
                // A timeout can occur after transport acceptance. Never automatically submit it again.
                $this->storage->transition($id, 'sending', 'unknown');
            } else {
                $this->storage->locked($id, function ($cart, $row) use ($id, $candidate) {
                    if ($row && $row['requested_at'] === $candidate['requested_at']
                        && $row['recipient_key'] === $candidate['recipient_key']) {
                        $this->storage->transition($id, 'pending', 'failed');
                    }
                });
            }
            $this->logger->error('Cart reminder handoff failed.', ['type' => $error::class, 'claimed' => $claimed]);
        }
    }

    private function check(int $id, ?array $rendered = null): ?array
    {
        return $this->storage->locked($id, function ($cart, $row) use ($id, $rendered) {
            if (!$row || $row['status'] !== 'pending' || $row['due_at'] > gmdate('Y-m-d H:i:s')) {
                return null;
            }
            if ($rendered && ($rendered['requested_at'] !== $row['requested_at']
                || $rendered['recipient_key'] !== $row['recipient_key'])) {
                return null;
            }
            $store = (int)$row['store_id'];
            if (!$cart || !$cart['store_active'] || (int)$cart['store_id'] !== $store) {
                $reason = !$cart ? 'missing' : (!$cart['store_active'] ? 'inactive' : 'changed');
            } else {
                $reason = $this->policy->decision(
                    $cart, $row, $this->config->mode($store), $this->config->delayMinutes($store), time()
                );
            }
            if ($reason === 'ready' && !$this->gateway->emailAllowed($store, $cart['email'])) {
                $reason = 'blocked';
            }
            if ($reason === 'waiting') {
                $next = min($this->policy->dueAt($cart, $row), strtotime($row['requested_at'] . ' UTC') + Policy::LIFETIME);
                $this->storage->transition($id, 'pending', 'pending', $next);
                return null;
            }
            if ($reason !== 'ready') {
                $this->storage->transition($id, 'pending', $reason);
                return null;
            }
            if ($rendered) {
                $this->storage->claim($id);
            }
            return [
                'store_id' => $store, 'email' => $cart['email'],
                'recipient_key' => $row['recipient_key'], 'requested_at' => $row['requested_at']
            ];
        });
    }
}
