<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\ViewModel\Campaign;

use KramKit\AbandonedCartRecovery\Model\Campaign\{Repository, Rules};
use Magento\Email\Model\ResourceModel\Template\CollectionFactory as EmailTemplates;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory as SalesRules;
use Magento\Store\Model\StoreManagerInterface;

class Admin implements ArgumentInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly StoreManagerInterface $stores,
        private readonly Repository $repo,
        private readonly Rules $rules,
        private readonly EmailTemplates $templates,
        private readonly SalesRules $salesRules
    ) {
    }

    public function stores(): array
    {
        return $this->stores->getStores();
    }

    public function storeId(): int
    {
        $available = $this->stores();
        $requested = $this->request->getParam('store');
        if ($requested === null) {
            return (int)array_key_first($available);
        }
        return is_scalar($requested) && ctype_digit((string)$requested) && isset($available[(int)$requested])
            ? (int)$requested : 0;
    }

    public function campaigns(): array
    {
        return $this->storeId() ? $this->repo->forStore($this->storeId()) : [];
    }

    public function campaign(): ?array
    {
        $id = $this->request->getParam('campaign_id', 0);
        if (is_scalar($id) && ctype_digit((string)$id) && (int)$id > 0) {
            $campaign = $this->repo->get((int)$id);
            return $campaign && (int)$campaign['store_id'] === $this->storeId() ? $campaign : null;
        }
        return ['campaign_id' => 0, 'revision' => 0, 'state' => 'draft', 'name' => '', 'seed_at' => null,
            'audience_summary' => null, 'draft' => $this->rules->preset($this->request->getParam('preset') === 'series')];
    }

    /** Retained submissions across revisions, including uncertain handoffs on retired revisions. */
    public function activity(int $id): array
    {
        $campaign = $id > 0 ? $this->repo->get($id) : null;
        if (!$campaign || (int)$campaign['store_id'] !== $this->storeId()) {
            return [];
        }
        $db = $this->repo->db();
        return $db->fetchAll($db->select()
            ->from(['d' => $this->repo->table('delivery')], [
                'step', 'channel', 'variant', 'status',
                'returns' => new \Magento\Framework\DB\Sql\Expression('COUNT(d.returned_at)'),
                'total' => new \Magento\Framework\DB\Sql\Expression('COUNT(*)')
            ])
            ->join(['e' => $this->repo->table('enrollment')], 'e.enrollment_id = d.enrollment_id', ['revision'])
            ->where('d.campaign_id = ?', $id)->where('e.store_id = ?', $this->storeId())
            ->group(['e.revision', 'd.step', 'd.channel', 'd.variant', 'd.status'])
            ->order(['e.revision DESC', 'd.step ASC', 'd.channel ASC', 'd.variant ASC', 'd.status ASC']));
    }

    public function templateChoices(): array
    {
        $options = [Rules::TEMPLATE => __('Cart Campaign'), 'kramkit_acr_campaign_followup' => __('Cart Campaign Follow-up')];
        foreach ($this->templates->create()->setOrder('template_code', 'ASC') as $template) {
            $options[(string)$template->getId()] = $template->getTemplateCode();
        }
        return $options;
    }

    public function ruleChoices(): array
    {
        $options = [0 => __('No coupon')];
        $store = $this->stores()[$this->storeId()];
        $rules = $this->salesRules->create()->addWebsiteFilter((int)$store->getWebsiteId())
            ->addFieldToFilter('is_active', 1)->setOrder('name', 'ASC');
        foreach ($rules as $rule) {
            $options[(int)$rule->getId()] = $rule->getName();
        }
        return $options;
    }
}
