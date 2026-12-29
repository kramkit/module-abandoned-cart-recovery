<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\ViewModel;

use KramKit\AbandonedCartRecovery\Model\Requests;
use Magento\Checkout\Model\Session as Checkout;
use Magento\Customer\Model\Session as Customer;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Reminder implements ArgumentInterface
{
    public function __construct(
        private readonly Checkout $checkout,
        private readonly Customer $customer,
        private readonly StoreManagerInterface $stores,
        private readonly Requests $requests,
        private readonly LoggerInterface $logger
    ) {
    }

    public function offer(): ?array
    {
        try {
            if (!$this->customer->isLoggedIn()) {
                return null;
            }
            return $this->requests->form(
                (int)$this->checkout->getQuoteId(),
                (int)$this->customer->getCustomerId(),
                (int)$this->stores->getStore()->getId()
            );
        } catch (\Throwable $error) {
            $this->logger->warning('Cart reminder unavailable.', ['type' => $error::class]);
            return null;
        }
    }
}
