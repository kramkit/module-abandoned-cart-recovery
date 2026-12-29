<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\ViewModel\GuestSeries;

use KramKit\AbandonedCartRecovery\Model\GuestSeries\Workflow;
use Magento\Checkout\Model\Session as CartSession;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Request\Http;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Offer implements ArgumentInterface
{
    public function __construct(
        private readonly Workflow $workflow,
        private readonly CartSession $cart,
        private readonly Session $customer,
        private readonly StoreManagerInterface $stores,
        private readonly Http $request,
        private readonly LoggerInterface $logger
    ) {
    }

    public function get(): ?array
    {
        if ($this->customer->isLoggedIn() || !$this->request->isSecure()) {
            return null;
        }
        try {
            return $this->workflow->offer((int)$this->cart->getQuoteId(), (int)$this->stores->getStore()->getId());
        } catch (\Throwable $error) {
            $this->logger->warning('Guest cart marketing offer unavailable.', ['type' => $error::class]);
            return null;
        }
    }
}
