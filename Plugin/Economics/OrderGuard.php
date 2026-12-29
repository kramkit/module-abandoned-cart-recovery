<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Plugin\Economics;

use KramKit\AbandonedCartRecovery\Model\Economics\Incentives;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Service\OrderService;

class OrderGuard
{
    public function __construct(private readonly Incentives $incentives)
    {
    }

    public function beforePlace(OrderService $subject, OrderInterface $order): array
    {
        $this->incentives->claim($order);
        return [$order];
    }
}
