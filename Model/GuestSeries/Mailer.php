<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\GuestSeries;

use KramKit\AbandonedCartRecovery\Model\Campaign\{OneClick, Signatures};
use KramKit\AbandonedCartRecovery\Model\Catalog\EmailSummary;
use KramKit\AbandonedCartRecovery\Model\Config;
use Magento\Framework\App\Area;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;

class Mailer
{
    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly Emulation $emulation,
        private readonly TransportBuilderFactory $builders,
        private readonly Signatures $signatures,
        private readonly OneClick $oneClick,
        private readonly EmailSummary $summary
    ) {
    }

    public function send(
        array $row,
        string $email,
        string $code,
        ?array $items,
        callable $allow,
        ?string $template = null
    ): bool {
        $storeId = (int)$row['store_id'];
        $verify = $items === null;
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            $store = $this->stores->getStore($storeId);
            $args = ['_nosid' => true, '_secure' => true, '_scope_to_url' => true];
            $open = $store->getUrl('cartrecovery/series/index', $args);
            $stop = $store->getUrl('cartrecovery/campaign/unsubscribe', $args + [
                '_query' => ['token' => $this->signatures->token('unsubscribe', $storeId, $row['recipient_key'])],
            ]);
            if (!$store->getIsActive() || (int)$this->stores->getStore()->getId() !== $storeId
                || parse_url($stop, PHP_URL_SCHEME) !== 'https' || parse_url($open, PHP_URL_SCHEME) !== 'https'
            ) {
                throw new \RuntimeException('Guest cart marketing requires secure links for the active store view.');
            }
            $open .= ($verify ? '#confirm=' : '#review=') . $code;
            if ($verify) {
                $template = 'kramkit_acr_series_verify';
            } elseif (!$template) {
                throw new \DomainException('Choose a guest marketing email template.');
            }
            $cartSummary = $items === null ? '' : $this->summary->html($items);
            $transport = $this->builders->create()->setTemplateIdentifier($template)
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars([
                    'store' => $store, 'open_url' => $open, 'unsubscribe_url' => $stop, 'code' => $code,
                    'items_html' => $cartSummary, 'cart_summary' => $cartSummary,
                    'has_cart_summary' => !empty($items['items']),
                ])->setFromByScope($this->config->identity($storeId), $storeId)->addTo($email)->getTransport();
            $message = $transport->getMessage();
            if (!$message instanceof EmailMessageInterface) {
                throw new \RuntimeException('Guest cart marketing transport did not expose the email.');
            }
            $body = html_entity_decode(quoted_printable_decode($message->getBodyText()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            foreach ([$open, $stop] as $url) {
                if (!preg_match('~href\s*=\s*(["\'])' . preg_quote($url, '~') . '\\1~i', $body)) {
                    throw new \RuntimeException('Guest cart marketing email requires the action and unsubscribe links.');
                }
            }
            if (!$verify) {
                $this->oneClick->attach($message, $stop, $storeId);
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
}
