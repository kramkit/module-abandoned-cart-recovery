<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel\Direct;

use Magento\Framework\App\Area;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;

class Sender
{
    public function __construct(
        private readonly Twilio $twilio,
        private readonly WhatsApp $whatsapp,
        private readonly Firebase $firebase,
        private readonly WebPush $webpush,
        private readonly StoreManagerInterface $stores,
        private readonly Emulation $emulation
    ) {
    }

    public function send(#[\SensitiveParameter] array $route, #[\SensitiveParameter] array $payload): array
    {
        $adapter = match ($route['provider']) {
            'twilio' => $this->twilio,
            'whatsapp' => $this->whatsapp,
            'firebase' => $this->firebase,
            'webpush' => $this->webpush,
            default => throw new \UnexpectedValueException('Unknown delivery provider.')
        };
        $this->emulation->startEnvironmentEmulation($payload['store_id'], Area::AREA_FRONTEND, true);
        try {
            if ($route['provider'] === 'twilio') {
                $payload['sender_name'] = $this->stores->getStore($payload['store_id'])->getFrontendName();
            }
            return $adapter->send($route['config'], $payload);
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }
}
