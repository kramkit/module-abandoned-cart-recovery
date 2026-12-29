<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

use KramKit\AbandonedCartRecovery\Model\Catalog\Cart;
use KramKit\AbandonedCartRecovery\Model\Channel\Gateway;
use Psr\Log\LoggerInterface;

class Processor
{
    public function __construct(
        private readonly Queue $queue,
        private readonly DeliveryGuard $guard,
        private readonly Gateway $gateway,
        private readonly Mailer $mailer,
        private readonly Cart $catalog,
        private readonly LoggerInterface $logger
    ) {
    }

    public function process(int $enrollmentId): void
    {
        $prepared = $this->queue->claim($enrollmentId, time());
        if (!$prepared) {
            return;
        }
        ['key' => $key, 'row' => $row, 'settings' => $settings, 'step' => $step, 'coupon' => $coupon] = $prepared;
        $storeId = (int)$row['store_id'];
        $customerId = (int)$row['customer_id'];
        $channel = $step['channel'];
        $releasing = false;
        $waiting = false;
        $summary = null;
        $allow = function () use ($storeId, $customerId, $key, $channel, &$summary, &$releasing, &$waiting): bool {
            $decision = $summary === null
                ? $this->guard->decision($storeId, $customerId, $key)
                : $this->guard->decisionForContent($storeId, $customerId, $key, $summary['revision']);
            $waiting = $decision === 'wait';
            $releasing = $decision === 'allow'
                && $this->gateway->allows($storeId, $customerId, $channel);
            return $releasing;
        };
        try {
            if ($channel === 'email') {
                $summary = $this->catalog->summary((int)$row['quote_id'], $storeId);
                if (!$summary['allowed']) {
                    $this->queue->close($key, 'suppressed', ['sending'], 'stock');
                    return;
                }
                $sent = $this->mailer->send($storeId, $prepared['email'], $settings, $step, $key,
                    $row['recipient_key'], $coupon, false, $allow, $summary);
                if ($sent) {
                    $this->guard->submitted($storeId, $customerId, $key);
                } elseif ($waiting) {
                    $this->queue->deferUnsent($key);
                } else {
                    $this->queue->close($key, 'suppressed');
                }
                return;
            }
            $links = $this->mailer->links($storeId, $key, $row['recipient_key']);
            $text = $this->mailer->relayText($storeId);
            if (!$allow()) {
                if ($waiting) {
                    $this->queue->deferUnsent($key);
                } else {
                    $this->queue->close($key, 'suppressed');
                }
                return;
            }
            $status = $this->gateway->send($storeId, $customerId, $channel, $key, $text,
                $links['cart_url'], $links['unsubscribe_url']);
            $this->queue->close($key, match ($status) {
                'submitted' => 'relayed',
                'suppressed', 'failed' => $status,
                default => 'unknown',
            }, ['sending']);
        } catch (\Throwable $error) {
            $this->queue->close($key, $releasing ? 'unknown' : 'failed');
            $this->logger->error('Campaign contact handoff failed.', ['type' => $error::class, 'released' => $releasing]);
        }
    }
}
