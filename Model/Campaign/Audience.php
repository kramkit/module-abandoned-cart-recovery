<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

use KramKit\AbandonedCartRecovery\Model\Catalog\Cart;
use KramKit\AbandonedCartRecovery\Model\Channel\Gateway;
use KramKit\AbandonedCartRecovery\Model\GuestSeries\Frequency;
use KramKit\AbandonedCartRecovery\Model\GuestSeries\Records as GuestSeries;
use Magento\Sales\Model\Order;

class Audience
{
    private const SAMPLE = 500;

    public function __construct(
        private readonly Repository $repo,
        private readonly Permissions $permissions,
        private readonly Rules $rules,
        private readonly QuietHours $quiet,
        private readonly Gateway $gateway,
        private readonly Cart $catalog,
        private readonly Frequency $contacts
    ) {
    }

    public function candidates(int $storeId, int $after, int $limit, int $now): array
    {
        $db = $this->repo->db();
        return $db->fetchCol($db->select()->from(['q' => $this->repo->native('quote')], 'entity_id')
            ->join(['p' => $this->repo->table('consent')],
                'p.customer_id = q.customer_id AND p.store_id = q.store_id', [])
            ->joinLeft(['e' => $this->repo->table('enrollment')], 'e.quote_id = q.entity_id', [])
            ->where('p.decision = ?', 'allowed')->where('e.quote_id IS NULL')
            ->where('q.store_id = ?', $storeId)->where('q.entity_id > ?', $after)
            ->where('q.updated_at >= ?', Repository::utc($now - Rules::LIFETIME))
            ->where('q.is_active = 1 AND q.customer_is_guest = 0 AND q.items_count > 0')
            ->order('q.entity_id ASC')->limit($limit));
    }

    public function quote(int $id): ?array
    {
        $db = $this->repo->db();
        $row = $db->fetchRow($db->select()->from(['q' => $this->repo->native('quote')], [
            'entity_id', 'store_id', 'customer_id', 'customer_is_guest', 'customer_email', 'is_active',
            'is_multi_shipping', 'items_count', 'items_qty', 'reserved_order_id', 'converted_at', 'subtotal',
            'quote_currency_code', 'created_at', 'updated_at',
        ])->joinLeft(['s' => $this->repo->native('store')], 's.store_id = q.store_id', [
            'website' => 'website_id', 'store_active' => 'is_active',
        ])->joinLeft(['c' => $this->repo->native('customer_entity')], 'c.entity_id = q.customer_id', [
            'group' => 'group_id',
        ])->where('q.entity_id = ?', $id));
        return $row ?: null;
    }

    public function lockQuote(int $id): void
    {
        $db = $this->repo->db();
        $db->fetchOne($db->select()->from($this->repo->native('quote'), 'entity_id')
            ->where('entity_id = ?', $id)->forUpdate(true));
    }

    public function base(?array $quote, array $campaign, array $settings, int $now, ?array $enrollment = null): array
    {
        if (!$quote || !(int)$quote['is_active'] || !(int)$quote['store_active']
            || (int)$quote['store_id'] !== (int)$campaign['store_id']
        ) {
            return ['reason' => 'inactive'];
        }
        if (!(int)$quote['customer_id'] || (int)$quote['customer_is_guest']) {
            return ['reason' => 'guest'];
        }
        if ((int)$quote['items_count'] < 1 || (float)$quote['items_qty'] <= 0) {
            return ['reason' => 'empty'];
        }
        if ($quote['reserved_order_id'] || $quote['converted_at'] || (int)$quote['is_multi_shipping']) {
            return ['reason' => 'checkout'];
        }
        if (strtotime($quote['updated_at'] . ' UTC') + Rules::LIFETIME <= $now
            || ($enrollment && $this->expiry($enrollment, $settings) <= $now)
        ) {
            return ['reason' => 'expired'];
        }
        $storeId = (int)$quote['store_id'];
        $customerId = (int)$quote['customer_id'];
        $email = $this->permissions->email($customerId, $storeId);
        if (!$email || ($quote['customer_email'] && strcasecmp($quote['customer_email'], $email) !== 0)) {
            return ['reason' => 'account'];
        }
        $consent = $this->permissions->current($storeId, $customerId);
        if (!$consent || ($enrollment && (
            $customerId !== (int)$enrollment['customer_id']
            || (int)$enrollment['consent_revision'] !== (int)$consent['revision']
            || !hash_equals($enrollment['recipient_key'], $consent['recipient_key'])
        ))) {
            return ['reason' => 'permission'];
        }
        if ($this->purchased($quote, $email)) {
            return ['reason' => 'purchased'];
        }
        $db = $this->repo->db();
        if ($db->fetchOne($db->select()->from($this->repo->native('quote'), 'entity_id')
            ->where('customer_id = ?', $customerId)->where('store_id = ?', $storeId)
            ->where('is_active = 1 AND items_count > 0 AND entity_id <> ?', $quote['entity_id'])
            ->where('(updated_at, entity_id) > (' . $db->quote($quote['updated_at']) . ', ' . (int)$quote['entity_id'] . ')')
            ->limit(1))
        ) {
            return ['reason' => 'newer_cart'];
        }
        $quoteId = (int)$quote['entity_id'];
        if ($db->fetchOne($db->select()->from($this->repo->native(GuestSeries::SERIES), 'quote_id')
            ->where('quote_id = ?', $quoteId)->where('verified_at IS NOT NULL'))
        ) {
            return ['reason' => 'guest_series'];
        }
        // A one-time service request takes priority. A campaign can never cancel that request.
        if ($db->fetchOne($db->select()->from($this->repo->native('kramkit_cart_reminder'), 'quote_id')
            ->where('customer_id = ?', $customerId)->where('status = ?', 'pending')->limit(1))
            || $db->fetchOne($db->select()->from($this->repo->native('kramkit_cart_handoff'), 'quote_id')
                ->where('quote_id = ?', $quoteId))
            || $db->fetchOne($db->select()->from($this->repo->native('kramkit_cart_guest'), 'quote_id')
                ->where('quote_id = ?', $quoteId)->where('status IN (?)', ['pending', 'sending', 'submitted', 'unknown']))
        ) {
            return ['reason' => 'requested_reminder'];
        }
        $quote = $this->includeProducts($quote, $settings);
        if (!$this->rules->matches($settings['conditions'], $quote)) {
            return ['reason' => 'conditions'];
        }
        if (!$this->catalog->allows($quoteId, $storeId)) {
            return ['reason' => 'stock'];
        }
        return ['reason' => 'eligible', 'email' => $email, 'consent' => $consent, 'quote' => $quote];
    }

    public function due(array $quote, array $enrollment, array $step): int
    {
        return max(
            strtotime($quote['updated_at'] . ' UTC') + $step['delay_minutes'] * 60,
            strtotime($enrollment['due_at'] . ' UTC')
        );
    }

    public function expiry(array $enrollment, array $settings): int
    {
        return strtotime($enrollment['enrolled_at'] . ' UTC') + min(Rules::LIFETIME, $settings['window_days'] * 86400);
    }

    public function frequency(int $now, string $key): int
    {
        return $this->contacts->next($now, $key);
    }

    public function comparison(array $campaign, int $now): array
    {
        $db = $this->repo->db();
        $ids = $db->fetchCol($db->select()->from($this->repo->native('quote'), 'entity_id')
            ->where('store_id = ?', $campaign['store_id'])->order('entity_id DESC')->limit(self::SAMPLE + 1));
        $summary = [
            'at' => $now, 'key' => bin2hex(random_bytes(32)), 'sampled' => min(count($ids), self::SAMPLE),
            'truncated' => count($ids) > self::SAMPLE, 'added' => 0, 'removed' => 0, 'retained' => 0,
            'draft' => [], 'previous' => [],
        ];
        foreach (array_slice($ids, 0, self::SAMPLE) as $id) {
            $quote = $this->quote((int)$id);
            $draft = $this->preview($quote, $campaign, $campaign['draft'], $now);
            $previous = $campaign['published']
                ? $this->preview($quote, $campaign, $campaign['published'], $now)
                : 'no_publication';
            foreach (['draft' => $draft, 'previous' => $previous] as $set => $reason) {
                $summary[$set][$reason] = ($summary[$set][$reason] ?? 0) + 1;
            }
            $qualified = ['eligible', 'quiet', 'frequency', 'waiting'];
            $included = in_array($draft, $qualified, true);
            $previously = in_array($previous, $qualified, true);
            if ($included || $previously) {
                ++$summary[$included ? ($previously ? 'retained' : 'added') : 'removed'];
            }
        }
        return $summary;
    }

    private function preview(?array $quote, array $campaign, array $settings, int $now): string
    {
        $result = $this->base($quote, $campaign, $settings, $now);
        if ($result['reason'] !== 'eligible') {
            return $result['reason'];
        }
        $matching = $result['quote'];
        $step = $this->firstMatchingStep($matching, $settings);
        if (!$step) {
            return 'step_conditions';
        }
        if (!$this->gateway->allows((int)$matching['store_id'], (int)$matching['customer_id'], $step['channel'])) {
            return 'channel';
        }
        if ($this->frequency($now, $result['consent']['recipient_key']) > $now) {
            return 'frequency';
        }
        if ($this->quiet->next($now, (int)$matching['store_id'], $settings) > $now) {
            return 'quiet';
        }
        $anchor = max(strtotime($matching['updated_at'] . ' UTC'), strtotime($result['consent']['changed_at'] . ' UTC'));
        return $anchor + $step['delay_minutes'] * 60 > $now ? 'waiting' : 'eligible';
    }

    public function firstMatchingStep(array $quote, array $settings): ?array
    {
        $index = $this->firstMatchingIndex($quote, $settings);
        return $index === null ? null : $settings['steps'][$index];
    }

    public function firstMatchingIndex(array $quote, array $settings, int $start = 0): ?int
    {
        $target = $start;
        while ($target >= 0) {
            $step = $settings['steps'][$target];
            if ($this->rules->matches($step['conditions'], $quote)) {
                return $target;
            }
            $target = $step['otherwise'];
        }
        return null;
    }

    private function purchased(array $quote, string $email): bool
    {
        $db = $this->repo->db();
        $orders = $db->select()->from(['o' => $this->repo->native('sales_order')], 'entity_id')->limit(1);
        if ($db->fetchOne((clone $orders)->where('o.quote_id = ?', $quote['entity_id']))) {
            return true;
        }
        $orders->join(['s' => $this->repo->native('store')], 's.store_id = o.store_id', [])
            ->where('s.website_id = ?', $quote['website'])->where('o.state <> ?', Order::STATE_CANCELED)
            ->where('o.created_at >= ?', $quote['created_at']);
        return (bool)$db->fetchOne((clone $orders)->where('o.customer_id = ?', $quote['customer_id']))
            || (bool)$db->fetchOne($orders->where('o.customer_email = ?', $email));
    }

    private function includeProducts(array $quote, array $settings): array
    {
        $sets = [$settings['conditions'], ...array_column($settings['steps'], 'conditions')];
        $quote['product'] = [];
        $quote['category'] = [];
        if (array_filter(array_column($sets, 'product')) || array_filter(array_column($sets, 'category'))) {
            $db = $this->repo->db();
            $quote['product'] = $db->fetchCol($db->select()->distinct()
                ->from($this->repo->native('quote_item'), 'product_id')->where('quote_id = ?', $quote['entity_id']));
            if ($quote['product'] && array_filter(array_column($sets, 'category'))) {
                $quote['category'] = $db->fetchCol($db->select()->distinct()
                    ->from($this->repo->native('catalog_category_product'), 'category_id')
                    ->where('product_id IN (?)', $quote['product']));
            }
        }
        return $quote;
    }
}
