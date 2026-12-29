<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\DataObject;

class Owner extends DataObject implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        $direct = match (explode('/', (string)$this->getPath())[1] ?? '') {
            'channel_sms' => [['value' => 'twilio', 'label' => __('Twilio SMS')]],
            'channel_whatsapp' => [['value' => 'whatsapp', 'label' => __('WhatsApp Cloud API')]],
            'channel_push' => [
                ['value' => 'firebase', 'label' => __('Firebase Cloud Messaging (app)')],
                ['value' => 'webpush', 'label' => __('Web Push (browser)')]
            ],
            default => []
        };
        return [
            ['value' => 'off', 'label' => __('Off')],
            ...$direct,
            ['value' => 'relay', 'label' => __('Magento via HTTPS Relay')],
            ['value' => 'external', 'label' => __('External Platform')]
        ];
    }
}
