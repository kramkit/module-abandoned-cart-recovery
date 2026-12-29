<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

use KramKit\AbandonedCartRecovery\Model\Catalog\EmailSummary;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\UrlFactory;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Mailer
{
    public function __construct(
        private readonly ScopeConfigInterface $scope,
        private readonly StoreManagerInterface $stores,
        private readonly Emulation $emulation,
        private readonly TransportBuilderFactory $builders,
        private readonly EmailSummary $summaries,
        private readonly OneClick $oneClick,
        private readonly Signatures $signatures,
        private readonly UrlFactory $storefrontUrls
    ) {
    }

    public function send(
        int $storeId,
        string $email,
        array $settings,
        array $step,
        string $deliveryKey,
        string $recipientKey,
        ?string $coupon,
        bool $seed,
        callable $allow,
        array $summary = []
    ): bool {
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            $store = $this->stores->getStore($storeId);
            if (!$store->getIsActive() || (int)$this->stores->getStore()->getId() !== $storeId
                || $this->scope->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, $storeId)
            ) {
                throw new \RuntimeException('The store is not ready to send campaign email.');
            }
            $links = $this->links($storeId, $deliveryKey, $recipientKey);
            if ($seed) {
                $summary = ['items' => [[
                    'name' => (string)__('Sample item'), 'variant' => '', 'qty' => '2', 'price' => '',
                ]], 'more' => false];
            }
            $transport = $this->builders->create()->setTemplateIdentifier($step['template'])
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars($links + [
                    'store' => $store, 'coupon' => $coupon ?? '', 'is_seed' => $seed,
                    'cart_summary' => $this->summaries->html($summary),
                    'has_cart_summary' => !empty($summary['items']),
                ])
                ->setFromByScope($settings['identity'], $storeId)
                ->addTo($email)
                ->getTransport();
            $message = $transport->getMessage();
            if (!$message instanceof EmailMessageInterface) {
                throw new \RuntimeException('The transport does not expose the rendered campaign email.');
            }
            $body = html_entity_decode(quoted_printable_decode($message->getBodyText()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            foreach ($links as $url) {
                $href = '~href\s*=\s*(["\'])' . preg_quote($url, '~') . '\\1~i';
                if (!preg_match($href, $body)) {
                    throw new \RuntimeException('The campaign template must link to the cart and unsubscribe pages.');
                }
            }
            if ($coupon !== null && !str_contains($body, $coupon)) {
                throw new \RuntimeException('The campaign template must display the eligible coupon code.');
            }
            if (!$seed) {
                $this->oneClick->attach($message, $links['unsubscribe_url'], $storeId);
            }
            if (!$allow()) {
                return false;
            }
            $transport->sendMessage();
            return true;
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    public function links(int $storeId, string $deliveryKey, string $recipientKey): array
    {
        $store = $this->stores->getStore($storeId);
        // The Admin area binds UrlInterface to the backend router. Template prefixes must match cron.
        $storefront = $this->storefrontUrls->create()->setScope($store);
        $links = [];
        foreach (['cart_url' => ['resume', $deliveryKey], 'unsubscribe_url' => ['unsubscribe', $recipientKey]]
            as $field => [$route, $id]
        ) {
            $url = $storefront->getUrl('cartrecovery/campaign/' . $route, [
                '_nosid' => true, '_secure' => true, '_scope_to_url' => true,
                '_query' => ['token' => $this->signatures->token($route, $storeId, $id)],
            ]);
            if (parse_url($url, PHP_URL_SCHEME) !== 'https' || strlen($url) > 2048) {
                throw new \RuntimeException('Campaign email requires secure storefront links.');
            }
            $links[$field] = $url;
        }
        return $links;
    }

    public function relayText(int $storeId): string
    {
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            return (string)__('Review your saved cart at %1.', $this->stores->getStore($storeId)->getFrontendName());
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }
}
