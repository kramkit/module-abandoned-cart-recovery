<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\ViewModel\Channel;

use KramKit\AbandonedCartRecovery\Model\Channel\Enrollment;
use Magento\Customer\Model\Session;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

class Preferences implements ArgumentInterface
{
    public function __construct(
        private readonly Enrollment $enrollment,
        private readonly Session $session,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function options(): array
    {
        return $this->session->isLoggedIn() ? $this->enrollment->options(
            (int)$this->stores->getStore()->getId(),
            (int)$this->session->getCustomerId()
        ) : [];
    }

    public function storeId(): int
    {
        return (int)$this->stores->getStore()->getId();
    }

    public function label(string $channel): Phrase
    {
        return match ($channel) {
            'sms' => __('SMS'),
            'whatsapp' => __('WhatsApp'),
            'push' => __('Push'),
            default => __('Other')
        };
    }
}
