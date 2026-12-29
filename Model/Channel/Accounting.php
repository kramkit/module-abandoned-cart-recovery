<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

use KramKit\AbandonedCartRecovery\Model\Campaign\DeliveryGuard;
use Magento\Framework\DB\Sql\Expression;
use Psr\Log\LoggerInterface;

class Accounting
{
    public function __construct(
        private readonly Registry $registry,
        private readonly DeliveryGuard $campaign,
        private readonly LoggerInterface $logger
    ) {
    }

    public static function accepted(): Expression
    {
        return new Expression("CASE WHEN purpose = 'campaign' AND accounting <> 'counted' THEN 'accepted' ELSE accounting END");
    }

    public static function terminal(): Expression
    {
        return new Expression("CASE WHEN purpose = 'campaign' AND accounting = 'none' THEN 'terminal' ELSE accounting END");
    }

    public function reconcile(): void
    {
        foreach ($this->registry->pendingAccounting(50) as $job) {
            try {
                if ($job['accounting'] === 'accepted') {
                    $this->campaign->submitted((int)$job['store_id'], (int)$job['customer_id'], $job['delivery_key']);
                    $state = 'counted';
                } else {
                    $status = match ($job['status']) {
                        'suppressed', 'opted_out' => 'suppressed',
                        'unknown' => 'unknown',
                        default => 'failed'
                    };
                    $this->campaign->closed((int)$job['store_id'], (int)$job['customer_id'], $job['delivery_key'], $status);
                    $state = 'closed';
                }
                $this->registry->db()->update($this->registry->table('job'), ['accounting' => $state], [
                    'dispatch_id = ?' => $job['dispatch_id'], 'accounting = ?' => $job['accounting']
                ]);
            } catch (\Throwable $error) {
                $this->logger->error('Cart recovery channel accounting could not be recorded.', ['type' => $error::class]);
            }
        }
    }
}
