<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Mailer
{
    public function __construct(
        private readonly Config $config,
        private readonly ScopeConfigInterface $scope,
        private readonly StoreManagerInterface $stores,
        private readonly Emulation $emulation,
        private readonly TransportBuilderFactory $builders
    ) {
    }

    /** Render first. The callback claims the request immediately before the transport handoff. */
    public function send(int $storeId, string $email, callable $claim): void
    {
        $this->deliver($storeId, $email, $this->config->template($storeId), [], $claim);
    }

    public function guest(int $storeId, string $email, bool $verification, string $code, string $stop, callable $claim): void
    {
        $this->deliver($storeId, $email, $verification ? 'kramkit_cart_verify' : 'kramkit_cart_return', [
            'code' => $code, 'stop_code' => $stop
        ], $claim);
    }

    private function deliver(int $storeId, string $email, string $template, array $vars, callable $claim): void
    {
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            $store = $this->stores->getStore($storeId);
            $url = $store->getUrl($vars ? 'cartrecovery/guest/index' : 'cartrecovery/cart/resume', [
                '_nosid' => true, '_secure' => true, '_scope_to_url' => true
            ]);
            if (!$store->getIsActive() || (int)$this->stores->getStore()->getId() !== $storeId
                || parse_url($url, PHP_URL_SCHEME) !== 'https'
                || $this->scope->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, $storeId)
            ) {
                throw new \RuntimeException('The store is not ready to send cart reminders.');
            }
            if ($vars) {
                $vars['open_url'] = $url . ($template === 'kramkit_cart_verify' ? '#confirm=' : '#review=') . $vars['code'];
                $vars['stop_url'] = $url . '#stop=' . $vars['stop_code'];
            }
            $transport = $this->builders->create()
                ->setTemplateIdentifier($template)
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars($vars + ['store' => $store, 'cart_url' => $url])
                ->setFromByScope($this->config->identity($storeId), $storeId)
                ->addTo($email)
                ->getTransport();
            if ($claim()) {
                $transport->sendMessage();
            }
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }
}
