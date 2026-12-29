<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Block\Adminhtml\Config;

use KramKit\AbandonedCartRecovery\Model\Campaign\Mailer;
use KramKit\AbandonedCartRecovery\Model\Channel\Settings;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Store\Model\ScopeInterface;

class Readiness extends Field
{
    public function __construct(
        Context $context,
        private readonly Settings $settings,
        private readonly Mailer $mailer,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function render(AbstractElement $element)
    {
        $store = (int)$this->getRequest()->getParam('store');
        $website = (int)$this->getRequest()->getParam('website');
        $html = '';
        foreach ($this->_storeManager->getStores() as $view) {
            $id = (int)$view->getId();
            if (($store && $id !== $store) || ($website && (int)$view->getWebsiteId() !== $website)) {
                continue;
            }
            $html .= '<p><strong>' . $this->escapeHtml($view->getName() . ' (' . $view->getCode() . ')') . '</strong></p>';
            $prefixes = $this->prefixes($id);
            foreach (Settings::RELAYS as $channel) {
                $owner = $this->_scopeConfig->getValue(
                    'kramkit_cart_recovery/channel_' . $channel . '/owner',
                    ScopeInterface::SCOPE_STORE,
                    $id
                );
                $route = $this->settings->route($id, $channel);
                $state = match ($owner) {
                    'off' => __('Off'),
                    'external' => __('External platform'),
                    default => $route ? __('Configured (%1)', $route['provider']) : __('Check credentials, limits and required fields')
                };
                if ($route && $owner === 'whatsapp' && (!$prefixes
                    || $prefixes[0] !== $route['config']['return_url_prefix']
                    || $prefixes[1] !== $route['config']['unsubscribe_url_prefix'])
                ) {
                    $state = __('Check WhatsApp button URL prefixes');
                }
                $html .= '<div>' . $this->escapeHtml(__('%1 — %2', strtoupper($channel), $state)) . '</div>';
            }
            if ($prefixes) {
                $html .= '<p>' . $this->escapeHtml(__('WhatsApp URL prefixes in button order')) . '</p>';
                foreach ($prefixes as $prefix) {
                    $html .= '<div><code>' . $this->escapeHtml($prefix) . '</code></div>';
                }
            } else {
                $html .= '<p>' . $this->escapeHtml(__('Check the secure storefront URL before configuring WhatsApp.')) . '</p>';
            }
        }
        return '<tr><td class="label">' . $this->escapeHtml($element->getLabel())
            . '</td><td colspan="3" style="overflow-wrap:anywhere">' . $html . '<p>'
            . $this->escapeHtml(__('Local configuration check only. No messages were sent.')) . '</p></td></tr>';
    }

    private function prefixes(int $store): array
    {
        try {
            $placeholder = str_repeat('0', 64);
            $links = $this->mailer->links($store, $placeholder, $placeholder);
            $prefixes = [];
            foreach (['cart_url', 'unsubscribe_url'] as $field) {
                $pattern = '~\A(https://.+/cartrecovery/campaign/(?:resume|unsubscribe)/?\?'
                    . '(?:___store=[a-zA-Z0-9_]+&)?token=)[a-f0-9]{128}\z~D';
                if (!preg_match($pattern, $links[$field], $matches)) {
                    return [];
                }
                $prefixes[] = $matches[1];
            }
            return $prefixes;
        } catch (\Throwable) {
            return [];
        }
    }
}
