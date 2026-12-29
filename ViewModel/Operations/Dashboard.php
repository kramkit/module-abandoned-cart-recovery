<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\ViewModel\Operations;

use KramKit\AbandonedCartRecovery\Controller\Adminhtml\Operations\Export;
use KramKit\AbandonedCartRecovery\Controller\Adminhtml\Operations\Suppression;
use KramKit\AbandonedCartRecovery\Model\Operations\Cohorts;
use KramKit\AbandonedCartRecovery\Model\Operations\Decisions;
use KramKit\AbandonedCartRecovery\Model\Operations\Filters;
use KramKit\AbandonedCartRecovery\Model\Operations\QueueHealth;
use KramKit\AbandonedCartRecovery\Model\Channel\Direct\Rejection;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Block\ArgumentInterface;

class Dashboard implements ArgumentInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly AuthorizationInterface $authorization,
        private readonly Filters $filters,
        private readonly Decisions $decisions,
        private readonly QueueHealth $health,
        private readonly Cohorts $cohorts
    ) {
    }

    public function data(): array
    {
        $now = time();
        $stores = $this->filters->stores();
        $filter = $this->filters->read($this->request, $now, $stores);
        $queues = $cron = $cohorts = $rows = [];
        $next = false;
        $storeId = $filter['store'];
        if ($storeId !== null) {
            $queues = $this->health->queues($storeId, $now);
            $cron = $this->health->cron($now);
            if ($filter['range'] !== null) {
                $cohorts = $this->cohorts->read($storeId, $filter['range'], $now);
                $offset = ($filter['page'] - 1) * Filters::PAGE_SIZE;
                $rows = $this->decisions->read($filter, Filters::PAGE_SIZE + 1, $offset);
                $next = count($rows) > Filters::PAGE_SIZE && $offset + Filters::PAGE_SIZE < Filters::ROW_LIMIT;
                $rows = array_slice($rows, 0, Filters::PAGE_SIZE);
            }
        }
        return compact('now', 'stores', 'filter', 'queues', 'cron', 'cohorts', 'rows', 'next');
    }

    public function canExport(): bool
    {
        return $this->authorization->isAllowed(Export::ADMIN_RESOURCE);
    }

    public function canSuppress(): bool
    {
        return $this->authorization->isAllowed(Suppression::ADMIN_RESOURCE);
    }

    public function source(string $source): Phrase
    {
        return match ($source) {
            'account' => __('Requested account reminders'),
            'guest' => __('Requested guest reminders'),
            'campaign' => __('Campaign enrollments'),
            'guest_series' => __('Verified guest marketing series'),
            'handoff' => __('Campaign handoffs'),
            'relay' => __('Channel dispatches')
        };
    }

    public function dateBasis(string $source): Phrase
    {
        return match ($source) {
            'account', 'guest', 'guest_series' => __('Request time'),
            'campaign' => __('Enrollment time'),
            'handoff' => __('Claim time'),
            'relay' => __('Last update time')
        };
    }

    public function status(string $status): Phrase
    {
        return match ($status) {
            'account' => __('Account ineligible'),
            'blocked' => __('Blocked address'),
            'bounced' => __('Hard bounce'),
            'cancelled' => __('Cancelled by shopper'),
            'changed' => __('Cart or recipient changed'),
            'channel' => __('Channel unavailable or blocked'),
            'checkout' => __('Checkout started'),
            'closed' => __('Request closed'),
            'complete' => __('Series complete'),
            'conditions' => __('Cart conditions changed'),
            'control' => __('Holdout'),
            'currency' => __('Cart currency changed'),
            'delivered' => __('Delivery confirmed'),
            'empty' => __('Cart empty'),
            'error' => __('Error'),
            'expired' => __('Expired'),
            'dead', 'failed' => __('Failed'),
            'guest' => __('Cart is a guest cart'),
            'inactive' => __('Inactive cart or store'),
            'kept' => __('Existing cart kept'),
            'missed' => __('Missed'),
            'missing' => __('Cart unavailable'),
            'newer_cart' => __('Newer active cart'),
            'opted_out' => __('Opted out'),
            'pending', 'queued' => __('Waiting for worker'),
            'permission' => __('Permission unavailable or changed'),
            'preview' => __('Preview complete'),
            'purchased' => __('Purchase found'),
            'relayed' => __('Queued for channel delivery'),
            'requested_reminder' => __('Requested reminder took priority'),
            'restored' => __('Cart restored'),
            'revision' => __('Campaign paused or changed'),
            'sending' => __('Handoff in progress'),
            'settings_changed' => __('Reminder settings changed'),
            'submitted' => __('Submitted'),
            'success' => __('Completed'),
            'suppressed' => __('Suppressed'),
            'unknown' => __('Handoff uncertain'),
            'verify' => __('Waiting for inbox verification'),
            'withdrawn' => __('Permission withdrawn'),
            default => __('Other')
        };
    }

    public function reason(?string $reason): Phrase
    {
        return Rejection::label($reason) ?? match ($reason) {
            'eligibility_changed', 'permission_changed' => __('Recipient or permission changed'),
            'campaign_changed' => __('Campaign or cart changed'),
            'invalid_payload' => __('Invalid encrypted payload'),
            'invalid_provider' => __('Check the delivery provider settings'),
            'subscription_expired' => __('Push subscription expired'),
            'invalid_relay' => __('Invalid relay configuration'),
            'provider_rate_limit' => __('Provider rate limit'),
            'provider_rejected', 'provider_failed' => __('Provider reported a failure'),
            'provider_hard_bounce' => __('Provider reported a hard bounce'),
            'provider_opt_out', 'opt_out' => __('Opt-out recorded'),
            'provider_suppressed' => __('Provider suppressed destination'),
            'provider_delivered' => __('Provider confirmed delivery'),
            'provider_accepted' => __('Provider accepted handoff'),
            'ambiguous_transport', 'ambiguous_response', 'worker_interrupted' => __('Acceptance unconfirmed'),
            'expired', 'campaign_wait' => __('Expired while waiting'),
            'quota_wait' => __('Store quota or cost budget'),
            null => __('—'),
            default => __('Other')
        };
    }

    public function channel(?string $channel): Phrase
    {
        return match ($channel) {
            'email' => __('Email'),
            'sms' => __('SMS'),
            'whatsapp' => __('WhatsApp'),
            'push' => __('Push'),
            default => __('—')
        };
    }

    public function health(string $health): Phrase
    {
        return match ($health) {
            'stalled' => __('Run appears stalled'),
            'attention' => __('Last scheduled attempt failed or was missed'),
            'recent' => __('Recent successful run'),
            'stale' => __('No recent successful run'),
            default => __('No completed run in retained history')
        };
    }

    public function age(?int $seconds): Phrase
    {
        return match (true) {
            $seconds === null => __('—'),
            $seconds < 60 => __('Under a minute'),
            $seconds < 3600 => __('%1 min', intdiv($seconds, 60)),
            $seconds < 86400 => __('%1 hr %2 min', intdiv($seconds, 3600), intdiv($seconds % 3600, 60)),
            default => __('%1 days %2 hr', intdiv($seconds, 86400), intdiv($seconds % 86400, 3600))
        };
    }

    public function rate(int $count, int $denominator): Phrase
    {
        return $denominator === 0 ? __('%1 / 0 (no eligible records)', $count)
            : __('%1 / %2 (%3%)', $count, $denominator, number_format(100 * $count / $denominator, 1));
    }
}
