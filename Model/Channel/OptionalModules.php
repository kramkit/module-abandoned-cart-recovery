<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Psr\Log\LoggerInterface;

class OptionalModules
{
    private const CONSENT = 'KramKit\\CookieConsent\\Api\\ConsentInterface';

    public function __construct(
        private readonly Manager $modules,
        private readonly ObjectManagerInterface $objects,
        private readonly Settings $settings,
        private readonly ManagerInterface $events,
        private readonly LoggerInterface $logger
    ) {
    }

    public function consentReceipt(int $store): ?string
    {
        if (!$this->settings->requiresCookieConsent($store)) {
            return '';
        }
        if (!$this->modules->isEnabled('KramKit_CookieConsent') || !interface_exists(self::CONSENT)) {
            return null;
        }
        try {
            $consent = $this->objects->get(self::CONSENT);
            if ($consent->allows($store, 'marketing')) {
                $receipt = $consent->receipt($store);
                return $receipt !== '' && strlen($receipt) <= 1024 ? $receipt : null;
            }
        } catch (\Exception $error) {
            $this->logger->warning('Cart recovery consent could not be evaluated.', ['type' => $error::class]);
        }
        return null;
    }

    public function permits(int $store, ?string $receipt): bool
    {
        if (!$this->settings->requiresCookieConsent($store)) {
            return true;
        }
        if (!$receipt || !$this->modules->isEnabled('KramKit_CookieConsent') || !interface_exists(self::CONSENT)) {
            return false;
        }
        try {
            return $this->objects->get(self::CONSENT)->permits($store, $receipt, 'marketing');
        } catch (\Exception $error) {
            $this->logger->warning('Cart recovery consent receipt could not be evaluated.', ['type' => $error::class]);
            return false;
        }
    }

    public function publish(int $store, string $channel, string $status): void
    {
        if (!$this->settings->webhookTelemetry($store) || !$this->modules->isEnabled('KramKit_Webhooks')) {
            return;
        }
        try {
            $this->events->dispatch('kramkit_recovery_channel_status', [
                'store_id' => $store, 'channel' => $channel, 'status' => $status
            ]);
        } catch (\Throwable $error) {
            $this->logger->warning('Cart recovery status telemetry could not be queued.', ['type' => $error::class]);
        }
    }
}
