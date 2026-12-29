<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\ViewModel\Channel;

use KramKit\AbandonedCartRecovery\Model\Channel\Review;
use KramKit\AbandonedCartRecovery\Model\Channel\Direct\Rejection;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

class Dispatches implements ArgumentInterface
{
    public function __construct(
        private readonly Review $review,
        private readonly RequestInterface $request,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function options(): array
    {
        $options = [];
        foreach ($this->stores->getStores() as $store) {
            $options[(int)$store->getId()] = $store->getName() . ' (' . $store->getCode() . ')';
        }
        return $options;
    }

    public function data(array $options): array
    {
        $id = filter_var($this->request->getParam('store', array_key_first($options)), FILTER_VALIDATE_INT);
        $reviewed = (string)$this->request->getParam('reviewed') === '1';
        return [
            'store' => isset($options[$id]) ? $id : null,
            'reviewed' => $reviewed,
            'rows' => isset($options[$id]) ? $this->review->rows($id, $reviewed) : []
        ];
    }

    public function status(string $code): Phrase
    {
        return match ($code) {
            'dead' => __('Failed'),
            'bounced' => __('Hard bounce'),
            'unknown' => __('Handoff uncertain'),
            default => __('Other')
        };
    }

    public function reason(?string $code): Phrase
    {
        return Rejection::label($code) ?? match ($code) {
            'provider_rate_limit' => __('Provider rate limit'),
            'provider_rejected', 'provider_failed' => __('Provider rejected or failed delivery'),
            'ambiguous_transport', 'ambiguous_response', 'worker_interrupted' => __('Provider acceptance is unconfirmed'),
            'expired', 'campaign_wait' => __('Expired while waiting'),
            'quota_wait' => __('Store quota or cost budget'),
            'invalid_payload' => __('Invalid encrypted payload'),
            'invalid_provider' => __('Check the delivery provider settings'),
            'subscription_expired' => __('Push subscription expired'),
            'invalid_relay' => __('Invalid relay destination'),
            'provider_hard_bounce' => __('Provider reported a hard bounce'),
            default => __('Other')
        };
    }

    public function channel(string $code): Phrase
    {
        return match ($code) {
            'sms' => __('SMS'),
            'whatsapp' => __('WhatsApp'),
            'push' => __('Push'),
            default => __('Other')
        };
    }
}
