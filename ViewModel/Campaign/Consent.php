<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\ViewModel\Campaign;

use KramKit\AbandonedCartRecovery\Model\Campaign\Permissions;
use Magento\Checkout\Model\Session as Checkout;
use Magento\Customer\Model\Session as Customer;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Consent implements ArgumentInterface
{
    public function __construct(
        private readonly Checkout $checkout,
        private readonly Customer $customer,
        private readonly StoreManagerInterface $stores,
        private readonly Permissions $permissions,
        private readonly LoggerInterface $logger
    ) {
    }

    public function offer(): ?array
    {
        if (!$this->customer->isLoggedIn()) {
            return null;
        }
        try {
            return $this->permissions->form((int)$this->checkout->getQuoteId(), (int)$this->customer->getCustomerId(),
                (int)$this->stores->getStore()->getId());
        } catch (\Throwable $error) {
            $this->logger->error('Could not load cart marketing permissions.', ['type' => $error::class]);
            return null;
        }
    }
}
