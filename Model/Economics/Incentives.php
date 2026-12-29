<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Economics;

use KramKit\AbandonedCartRecovery\Model\Campaign\Permissions;
use KramKit\AbandonedCartRecovery\Model\Campaign\Repository;
use KramKit\AbandonedCartRecovery\Model\Storage;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\SalesRule\Api\Data\CouponInterface;
use Magento\SalesRule\Model\CouponFactory;
use Magento\SalesRule\Model\ResourceModel\Coupon as CouponResource;
use Magento\SalesRule\Model\ResourceModel\Rule as RuleResource;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\RuleFactory;
use Magento\Store\Model\StoreManagerInterface;

class Incentives
{
    public function __construct(
        private readonly Storage $storage,
        private readonly ResourceConnection $resources,
        private readonly Ledger $ledger,
        private readonly Offers $offers,
        private readonly Settings $settings,
        private readonly CartMargin $margin,
        private readonly Permissions $permissions,
        private readonly Repository $campaigns,
        private readonly RuleFactory $rules,
        private readonly RuleResource $ruleResource,
        private readonly CouponFactory $couponFactory,
        private readonly CouponResource $couponResource,
        private readonly StoreManagerInterface $stores,
        private readonly TimezoneInterface $dates
    ) {
    }

    public function issue(
        int $storeId,
        int $campaignId,
        int $revision,
        int $customerId,
        int $quoteId,
        int $ruleId
    ): ?string {
        $budget = $this->settings->budgetCents($storeId);
        $margin = $this->settings->marginBasisPoints($storeId);
        $hours = $this->settings->expiryHours($storeId);
        if (!$budget || $margin === null || !$hours || !$ruleId) {
            return null;
        }
        $key = ['store_id' => $storeId, 'campaign_id' => $campaignId, 'revision' => $revision,
            'customer_id' => $customerId, 'quote_id' => $quoteId];
        $assignment = $this->ledger->find($key);
        if (!$assignment || $assignment['offer_arm'] !== 'offer' || !$assignment['first_submission_at']) {
            return null;
        }
        $now = gmdate('Y-m-d H:i:s');
        $context = $this->campaignContext($key);
        $step = $context['definition']['steps'][$context['enrollment']['step'] ?? -1] ?? [];
        if (!$context || $context['enrollment']['status'] !== 'pending'
            || (int)$context['enrollment']['step'] <= 0 || $context['enrollment']['due_at'] > $now
            || (int)($step['rule_id'] ?? 0) !== $ruleId || (int)($step['delay_minutes'] ?? 0) <= 0
            || $assignment['window_end'] <= $now) {
            return null;
        }

        $quote = $this->originQuote($quoteId, $storeId, $customerId);
        $store = $this->stores->getStore($storeId);
        $currency = (string)$store->getBaseCurrencyCode();
        if (!$quote || $quote['base_currency_code'] !== $currency || !preg_match('/^[A-Z]{3}$/D', $currency)) {
            return null;
        }
        $rule = $this->rule($ruleId);
        $amount = $this->ruleAmount($rule, $storeId, (int)$quote['customer_group_id']);
        if (!$amount || !$this->margin->permits($this->originLines($quoteId), $amount, $margin)) {
            return null;
        }

        return $this->offers->atomic(function () use ($storeId, $campaignId, $revision, $customerId, $quoteId, $ruleId,
            $assignment, $hours, $margin, $currency, $amount, $rule, $budget) {
            $balance = $this->offers->lockBudget($storeId, $currency);
            $previous = $this->offers->assignment((int)$assignment['assignment_id']);
            if ($previous) {
                if ($previous['status'] !== 'reserved' || (int)$previous['rule_id'] !== $ruleId
                    || $previous['currency'] !== $currency) {
                    return null;
                }
                $coupon = $this->couponFactory->create();
                $this->couponResource->load($coupon, (int)$previous['coupon_id']);
                return $coupon->getCode() ?: null;
            }
            if ((int)$balance['reserved_cents'] + (int)$balance['claimed_cents'] + $amount > $budget) {
                return null;
            }
            $coupon = $this->couponFactory->create();
            $coupon->setRuleId($ruleId);
            $coupon->setCode(Offers::PREFIX . strtoupper(bin2hex(random_bytes(16))));
            $coupon->setUsageLimit(1);
            $coupon->setUsagePerCustomer(1);
            $coupon->setTimesUsed(0);
            $coupon->setType(CouponInterface::TYPE_GENERATED);
            $this->couponResource->save($coupon);
            $this->offers->insert([
                'assignment_id' => $assignment['assignment_id'], 'coupon_id' => $coupon->getCouponId(),
                'store_id' => $storeId, 'campaign_id' => $campaignId, 'revision' => $revision,
                'customer_id' => $customerId, 'quote_id' => $quoteId, 'rule_id' => $ruleId,
                'currency' => $currency, 'amount_cents' => $amount, 'margin_bps' => $margin,
                'rule_hash' => $this->ruleHash($rule), 'status' => 'reserved',
                'expires_at' => min($assignment['window_end'], gmdate('Y-m-d H:i:s', time() + $hours * 3600))
            ], $balance);
            return $coupon->getCode();
        });
    }

    public function resolve(string $code): ?array
    {
        return $this->offers->resolve($code);
    }

    public function canApply(array $offer, Quote $quote, Rule $rule): bool
    {
        if (!$offer || (int)$offer['rule_id'] !== (int)$rule->getId() || (bool)$quote->getIsMultiShipping()
            || !$this->eligible($offer, (int)$quote->getStoreId(), (int)$quote->getCustomerId(),
                (bool)$quote->getCustomerIsGuest(), (string)$quote->getBaseCurrencyCode(), (int)$quote->getCustomerGroupId(),
                $rule)) {
            return false;
        }
        $lines = [];
        foreach ($quote->getAllItems() as $item) {
            $lines[] = ['product_type' => $item->getProductType(), 'base_cost' => $item->getBaseCost(),
                'quantity' => $item->getQty(), 'base_row_total' => $item->getBaseRowTotal()];
        }
        return $this->margin->permits($lines, (int)$offer['amount_cents'], $this->marginFloor($offer));
    }

    /** Consume before Magento can make a payment call. An ambiguous failure retains the single-use claim. */
    public function claim(OrderInterface $order): void
    {
        $offer = $this->resolve((string)$order->getCouponCode());
        if ($offer === null) {
            return;
        }
        if (!$offer || $this->storage->db()->getTransactionLevel() > 0) {
            $this->reject();
        }
        $this->offers->atomic(function () use ($order, $offer) {
            $balance = $this->offers->lockBudget((int)$offer['store_id'], $offer['currency']);
            $current = $this->offers->lock((int)$offer['offer_id']);
            $rule = $this->rule((int)$offer['rule_id']);
            if (!$current || (int)$balance['reserved_cents'] + (int)$balance['claimed_cents']
                > $this->settings->budgetCents((int)$order->getStoreId())
                || !$this->eligible($current, (int)$order->getStoreId(), (int)$order->getCustomerId(),
                    (bool)$order->getCustomerIsGuest(), (string)$order->getBaseCurrencyCode(),
                    (int)$order->getCustomerGroupId(), $rule)
                || !$this->orderQuoteMatches($order) || !$this->validOrderTotals($order, $current)) {
                $this->reject();
            }
            $this->offers->claim($current, $balance);
        });
    }

    private function orderQuoteMatches(OrderInterface $order): bool
    {
        $db = $this->storage->db();
        return (bool)$db->fetchOne($db->select()->from($this->resources->getTableName('quote'), 'entity_id')
            ->where('entity_id = ?', (int)$order->getQuoteId())->where('store_id = ?', (int)$order->getStoreId())
            ->where('customer_id = ?', (int)$order->getCustomerId())->where('customer_is_guest = 0')
            ->where('is_multi_shipping = 0'));
    }

    private function validOrderTotals(OrderInterface $order, array $offer): bool
    {
        $lines = [];
        $discount = 0.0;
        $rules = $this->ruleIds((string)$order->getAppliedRuleIds());
        foreach ($order->getItems() as $item) {
            $discount += (float)$item->getBaseDiscountAmount();
            $rules = array_merge($rules, $this->ruleIds((string)$item->getAppliedRuleIds()));
            $lines[] = ['product_type' => $item->getProductType(), 'base_cost' => $item->getBaseCost(),
                'quantity' => $item->getQtyOrdered(), 'base_row_total' => $item->getBaseRowTotal()];
        }
        return array_values(array_unique($rules)) === [(int)$offer['rule_id']]
            && $discount > 0 && $discount <= (int)$offer['amount_cents'] / 100 + 0.00001
            && abs((float)$order->getBaseDiscountAmount() + $discount) < 0.0001
            && abs((float)$order->getBaseShippingDiscountAmount()) < 0.0001
            && $this->margin->permits($lines, (int)$offer['amount_cents'], $this->marginFloor($offer));
    }

    private function eligible(
        array $offer,
        int $storeId,
        int $customerId,
        bool $guest,
        string $currency,
        int $groupId,
        Rule $rule
    ): bool {
        return !$guest && $customerId > 0 && (int)$offer['customer_id'] === $customerId
            && (int)$offer['store_id'] === $storeId && $offer['currency'] === $currency
            && $offer['status'] === 'reserved' && $offer['expires_at'] > gmdate('Y-m-d H:i:s')
            && $this->settings->budgetCents($storeId) > 0 && $this->settings->marginBasisPoints($storeId) !== null
            && $this->ruleAmount($rule, $storeId, $groupId) === (int)$offer['amount_cents']
            && $this->ruleHash($rule) === $offer['rule_hash'] && $this->campaignContext($offer) !== null;
    }

    private function campaignContext(array $key): ?array
    {
        $campaign = $this->campaigns->get((int)$key['campaign_id']);
        if (!$campaign || $campaign['state'] !== 'published' || (int)$campaign['store_id'] !== (int)$key['store_id']
            || (int)$campaign['revision'] !== (int)$key['revision'] || !$campaign['published']) {
            return null;
        }
        $active = $this->permissions->current((int)$key['store_id'], (int)$key['customer_id']);
        if (!$active) {
            return null;
        }
        $db = $this->storage->db();
        $enrollment = $db->fetchRow($db->select()->from($this->resources->getTableName('kramkit_acr_enrollment'))
            ->where('campaign_id = ?', (int)$key['campaign_id'])->where('revision = ?', (int)$key['revision'])
            ->where('store_id = ?', (int)$key['store_id'])->where('customer_id = ?', (int)$key['customer_id'])
            ->where('quote_id = ?', (int)$key['quote_id']));
        if (!$enrollment || (int)$enrollment['consent_revision'] !== (int)$active['revision']
            || !hash_equals($enrollment['recipient_key'], $active['recipient_key'])) {
            return null;
        }
        return ['definition' => $campaign['published'], 'enrollment' => $enrollment];
    }

    private function originQuote(int $quoteId, int $storeId, int $customerId): ?array
    {
        $db = $this->storage->db();
        return $db->fetchRow($db->select()->from($this->resources->getTableName('quote'))
            ->where('entity_id = ?', $quoteId)->where('store_id = ?', $storeId)
            ->where('customer_id = ?', $customerId)->where('customer_is_guest = 0')->where('is_active = 1')
            ->where('is_multi_shipping = 0')->where("COALESCE(coupon_code, '') = ''")
            ->where("COALESCE(applied_rule_ids, '') = ''")) ?: null;
    }

    private function originLines(int $quoteId): array
    {
        $db = $this->storage->db();
        return $db->fetchAll($db->select()->from($this->resources->getTableName('quote_item'),
            ['product_type', 'base_cost', 'quantity' => 'qty', 'base_row_total'])->where('quote_id = ?', $quoteId));
    }

    private function rule(int $id): Rule
    {
        $rule = $this->rules->create();
        $this->ruleResource->load($rule, $id);
        return $rule;
    }

    private function ruleAmount(Rule $rule, int $storeId, int $groupId): int
    {
        $websiteId = (int)$this->stores->getStore($storeId)->getWebsiteId();
        $amount = (float)$rule->getDiscountAmount();
        $cents = (int)round($amount * 100);
        return $rule->getId() && $rule->getIsActive()
            && (int)$rule->getCouponType() === Rule::COUPON_TYPE_SPECIFIC && $rule->getUseAutoGeneration()
            && $rule->getSimpleAction() === Rule::CART_FIXED_ACTION && !$rule->getApplyToShipping()
            && !(int)$rule->getSimpleFreeShipping() && $rule->getStopRulesProcessing()
            && !$rule->getDiscountQty() && !$rule->getDiscountStep()
            && in_array($websiteId, array_map('intval', (array)$rule->getWebsiteIds()), true)
            && in_array($groupId, array_map('intval', (array)$rule->getCustomerGroupIds()), true)
            && $this->dates->isScopeDateInInterval($storeId, $rule->getFromDate(), $rule->getToDate())
            && $amount > 0 && $amount <= 99999999 && abs($amount * 100 - $cents) < 0.000001
            ? $cents : 0;
    }

    private function ruleHash(Rule $rule): string
    {
        // Magento clears the serialized fields when it loads the condition trees during totals collection.
        return hash('sha256', json_encode([
            $rule->getConditions()->asArray(), $rule->getActions()->asArray(),
            (string)$rule->getFromDate(), (string)$rule->getToDate()
        ], JSON_THROW_ON_ERROR));
    }

    private function marginFloor(array $offer): int
    {
        return max((int)$offer['margin_bps'], $this->settings->marginBasisPoints((int)$offer['store_id']) ?? 10000);
    }

    private function ruleIds(string $ids): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $ids))));
    }

    private function reject(): never
    {
        throw new LocalizedException(__('This recovery coupon is unavailable. Remove it to continue checking out.'));
    }
}
