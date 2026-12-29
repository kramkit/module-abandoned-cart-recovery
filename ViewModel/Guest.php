<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\ViewModel;

use KramKit\AbandonedCartRecovery\Model\{Binding, Config, Storage};
use KramKit\AbandonedCartRecovery\Model\Guest\Records;
use Magento\Checkout\Model\Session as CartSession;
use Magento\Customer\Model\Session;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Guest implements ArgumentInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly Binding $binding,
        private readonly Storage $storage,
        private readonly Records $records,
        private readonly CartSession $cart,
        private readonly Session $customer,
        private readonly StoreManagerInterface $stores,
        private readonly LoggerInterface $logger
    ) {
    }

    public function offer(): ?array
    {
        try {
            $store = (int)$this->stores->getStore()->getId();
            $id = (int)$this->cart->getQuoteId();
            if (!$id || !$this->config->guests($store) || $this->customer->isLoggedIn()
                || !$this->records->validCart($this->storage->cart($id), $store)) {
                return null;
            }
            $delay = $this->config->delayMinutes($store);
            $preview = $this->config->mode($store) !== Config::LIVE;
            $row = $this->records->row($id);
            $pending = $row && in_array($row['status'], ['verify', 'pending'], true)
                && $row['expires_at'] > gmdate('Y-m-d H:i:s');
            if (!$pending && $row && $row['expires_at'] > gmdate('Y-m-d H:i:s')) {
                return null;
            }
            $signature = $this->binding->guest('request', [$store, $id, $delay, $preview, $row['stop_key'] ?? '']);
            return compact('delay', 'preview', 'pending', 'signature');
        } catch (\Throwable $error) {
            $this->logger->warning('Guest reminder unavailable.', ['type' => $error::class]);
            return null;
        }
    }

    public function showLink(): bool
    {
        return $this->customer->isLoggedIn() || $this->offer() !== null;
    }
}
