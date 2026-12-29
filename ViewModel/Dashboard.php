<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\ViewModel;

use KramKit\AbandonedCartRecovery\Model\Report;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

class Dashboard implements ArgumentInterface
{
    public function __construct(
        private readonly Report $report,
        private readonly StoreManagerInterface $stores,
        private readonly RequestInterface $request
    ) {
    }

    public function options(): array
    {
        $options = [];
        foreach ($this->stores->getStores() as $store) {
            if ($store->getIsActive()) {
                $options[(int)$store->getId()] = $store->getName() . ' (' . $store->getCode() . ')';
            }
        }
        return $options;
    }

    public function data(array $options): ?array
    {
        $id = filter_var($this->request->getParam('store', array_key_first($options)), FILTER_VALIDATE_INT);
        return isset($options[$id]) ? $this->report->read($id) : null;
    }

    public function label(string $code): Phrase
    {
        return match ($code) {
            'off' => __('Off'),
            'live' => __('Live'),
            'preview' => __('Preview only'),
            'inactive' => __('Inactive cart or store'),
            'missing' => __('Cart removed'),
            'checkout' => __('Order placed or checkout reserved'),
            'empty' => __('Empty cart'),
            'guest' => __('Guest cart'),
            'account' => __('Account or email unavailable'),
            'no_request' => __('No reminder requested'),
            'closed' => __('Request already closed or claimed'),
            'changed' => __('Owner, recipient or store changed'),
            'settings_changed' => __('Mode or delay changed'),
            'blocked' => __('Mail delivery blocked'),
            'expired' => __('Request expired'),
            'waiting' => __('Waiting for inactivity'),
            'ready' => __('Eligible for live processing'),
            'verify' => __('Awaiting email verification'),
            'kept' => __('Kept current cart'),
            'restored' => __('Restored selected items'),
            'pending' => __('Pending'),
            'cancelled' => __('Cancelled by shopper'),
            'sending' => __('Claimed by a worker'),
            'submitted' => __('Submitted to mail transport'),
            'failed' => __('Preparation failed'),
            'unknown' => __('Handoff uncertain, review before contacting'),
            default => __('Other')
        };
    }
}
