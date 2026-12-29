<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\ViewModel\Economics;

use KramKit\AbandonedCartRecovery\Model\Campaign\Repository;
use KramKit\AbandonedCartRecovery\Model\Economics\Report;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

class Dashboard implements ArgumentInterface
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly RequestInterface $request,
        private readonly Repository $campaigns,
        private readonly Report $report
    ) {
    }

    public function data(): array
    {
        $stores = [];
        foreach ($this->stores->getStores() as $store) {
            $stores[(int)$store->getId()] = $store->getName() . ' (' . $store->getCode() . ')';
        }
        $storeId = $this->selected('store', array_keys($stores));
        $campaigns = $revisions = $currencies = $budget = [];
        $campaignId = $revision = null;
        if ($storeId !== null) {
            $budget = $this->report->budgets($storeId);
            $budget['currency'] = $this->stores->getStore($storeId)->getBaseCurrencyCode();
            foreach ($this->campaigns->forStore($storeId) as $campaign) {
                $campaigns[(int)$campaign['campaign_id']] = $campaign['name'];
            }
            $campaignId = $this->selected('campaign', array_keys($campaigns));
            if ($campaignId !== null) {
                $revisions = $this->report->revisions($storeId, $campaignId);
                $revision = $this->selected('revision', $revisions);
                if ($revision !== null) {
                    $currencies = $this->report->read($storeId, $campaignId, $revision);
                }
            }
        }

        return compact('stores', 'campaigns', 'revisions', 'storeId', 'campaignId', 'revision', 'currencies', 'budget');
    }

    public function arm(string $arm): Phrase
    {
        return match ($arm) {
            'control' => __('Marketing holdout'),
            'treatment' => __('Marketing treatment'),
            'no_offer' => __('Treatment without an offer'),
            'offer' => __('Treatment eligible for a delayed offer'),
        };
    }

    public function comparison(array $value): Phrase
    {
        return match ($value['state']) {
            'ready' => __('%1 per recipient (95% confidence interval %2 to %3)',
                $this->amount($value['difference']), $this->amount($value['lower']), $this->amount($value['upper'])),
            'cost' => __('Product costs are missing for one or more mature recipients.'),
            'sample' => __('At least 30 recipients per group need to complete the outcome window.'),
            'target' => __('Set a minimum detectable improvement before enrolling recipients.'),
            'variation' => __('There is no observed variation in recipient contribution.'),
            'power' => __('The sample can detect %1 or more at 80% power. More observations are needed for the selected improvement.',
                $this->amount($value['detectable']))
        };
    }

    public function amount(float $value): string
    {
        return number_format($value, 2);
    }

    private function selected(string $name, array $choices): ?int
    {
        $requested = filter_var($this->request->getParam($name), FILTER_VALIDATE_INT);
        return in_array($requested, $choices, true) ? $requested : ($choices[0] ?? null);
    }
}
