<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel\Direct;

use Magento\Framework\Phrase;

/** Only these local reason codes may reach the queue, the dashboard and its exports. */
final class Rejection
{
    public const REASONS = [
        'twilio_recipient', 'twilio_sender', 'whatsapp_recipient', 'whatsapp_template',
        'whatsapp_parameters', 'provider_access', 'provider_size'
    ];

    public static function reason(string $provider, int $status, ?int $code): string
    {
        if ($provider === 'relay') {
            return 'provider_rejected';
        }
        return match ([$provider, $code]) {
            ['twilio', 21608] => 'twilio_recipient',
            ['twilio', 21606] => 'twilio_sender',
            ['whatsapp', 131030] => 'whatsapp_recipient',
            ['whatsapp', 132001] => 'whatsapp_template',
            ['whatsapp', 132000], ['whatsapp', 132012] => 'whatsapp_parameters',
            default => match ($status) {
                401, 403 => 'provider_access',
                413 => 'provider_size',
                default => 'provider_rejected'
            }
        };
    }

    public static function label(?string $reason): ?Phrase
    {
        return match ($reason) {
            'twilio_recipient' => __('Verify the recipient in Twilio and check account restrictions.'),
            'twilio_sender' => __('Check that the Twilio sender belongs to this account and supports SMS.'),
            'whatsapp_recipient' => __('Check the WhatsApp sender and verify the test recipient in Meta API Setup.'),
            'whatsapp_template' => __('Check WhatsApp template approval, name and language.'),
            'whatsapp_parameters' => __('Check the WhatsApp template variables and button order.'),
            'provider_access' => __('Check provider credentials, permissions and project access.'),
            'provider_size' => __('Shorten the message and check provider size limits.'),
            default => null
        };
    }
}
