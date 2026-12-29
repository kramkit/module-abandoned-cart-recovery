<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Economics;

use KramKit\AbandonedCartRecovery\Model\Campaign\Permissions;
use KramKit\AbandonedCartRecovery\Model\Storage;
use Magento\Framework\App\ResourceConnection;

class Ledger
{
    public const ASSIGNMENT = 'kramkit_acr_assignment';
    public const DESIGN = 'kramkit_acr_design';

    public function __construct(
        private readonly Storage $storage,
        private readonly ResourceConnection $resources,
        private readonly Settings $settings,
        private readonly Permissions $permissions
    ) {
    }

    public function assign(
        int $storeId,
        int $campaignId,
        int $revision,
        int $customerId,
        int $quoteId,
        int $holdoutPercent,
        int $windowDays
    ): string {
        $key = $this->key($storeId, $campaignId, $revision, $customerId);
        $existing = $this->find($key);
        if ($existing) {
            return (int)$existing['quote_id'] === $quoteId ? $existing['arm'] : 'excluded';
        }
        if ($windowDays < 1 || $windowDays > 30 || $holdoutPercent < 0 || $holdoutPercent > 99) {
            return 'excluded';
        }
        $db = $this->storage->db();
        // Only the permissioned campaign enrollment flow calls this method.
        $campaign = $db->fetchRow($db->select()->from($this->table('kramkit_acr_campaign'), ['published'])
            ->where('campaign_id = ?', $campaignId)->where('revision = ?', $revision)
            ->where('store_id = ?', $storeId)->where('state = ?', 'published'));
        $definition = $campaign ? json_decode((string)$campaign['published'], true) : null;
        $currency = (string)$db->fetchOne($db->select()->from($this->table('quote'), 'quote_currency_code')
            ->where('entity_id = ?', $quoteId)->where('store_id = ?', $storeId)->where('customer_id = ?', $customerId)
            ->where('customer_is_guest = 0')->where('is_active = 1'));
        if (!$definition || !$this->permissions->current($storeId, $customerId)
            || (int)($definition['holdout_percent'] ?? -1) !== $holdoutPercent
            || (int)($definition['window_days'] ?? 0) !== $windowDays || !preg_match('/^[A-Z]{3}$/D', $currency)) {
            return 'excluded';
        }
        $overlap = $db->fetchOne($db->select()->from($this->table(self::ASSIGNMENT), 'assignment_id')
            ->where('store_id = ?', $storeId)->where('customer_id = ?', $customerId)
            ->where('window_end > UTC_TIMESTAMP()')->limit(1));
        if ($overlap) {
            return 'excluded';
        }
        $hasOffers = false;
        foreach ($definition['steps'] ?? [] as $step) {
            $hasOffers = $hasOffers || (int)($step['rule_id'] ?? 0) > 0;
        }
        $now = time();
        $arm = random_int(1, 100) <= $holdoutPercent ? 'control' : 'treatment';
        $offerArm = $arm === 'treatment' && $hasOffers
            ? (random_int(0, 1) === 0 ? 'no_offer' : 'offer')
            : null;
        $desKey = ['store_id' => $storeId, 'campaign_id' => $campaignId, 'revision' => $revision,
            'currency' => $currency];
        $db->insertOnDuplicate($this->table(self::DESIGN), $desKey + [
            'minimum_improvement' => $this->settings->minimumImprovement($storeId),
            'holdout_percent' => $holdoutPercent,
            'window_days' => $windowDays
        ], ['currency']);
        $db->insertOnDuplicate($this->table(self::ASSIGNMENT), $key + [
            'quote_id' => $quoteId, 'arm' => $arm, 'offer_arm' => $offerArm, 'currency' => $currency,
            'assigned_at' => gmdate('Y-m-d H:i:s', $now),
            'window_end' => gmdate('Y-m-d H:i:s', $now + $windowDays * 86400)
        ], ['customer_id']);
        // A concurrent enrollment can win the unique recipient key.
        $written = $this->find($key, $db->getTransactionLevel() > 0);
        return (int)($written['quote_id'] ?? 0) === $quoteId ? $written['arm'] : 'excluded';
    }

    public function submitted(
        int $storeId,
        int $campaignId,
        int $revision,
        int $customerId,
        int $quoteId,
        float $cost
    ): void {
        if (!is_finite($cost) || $cost < 0 || $cost > 99999999) {
            throw new \InvalidArgumentException('The campaign submission cost is outside the supported range.');
        }
        $db = $this->storage->db();
        $db->update($this->table(self::ASSIGNMENT), [
            'first_submission_at' => new \Zend_Db_Expr('COALESCE(first_submission_at, UTC_TIMESTAMP())'),
            'submission_count' => new \Zend_Db_Expr('submission_count + 1'),
            'contact_cost' => new \Zend_Db_Expr('contact_cost + ' . number_format($cost, 4, '.', ''))
        ], $this->match($storeId, $campaignId, $revision, $customerId, $quoteId));
    }

    public function returned(int $storeId, int $campaignId, int $revision, int $customerId, int $quoteId): void
    {
        $this->storage->db()->update($this->table(self::ASSIGNMENT), [
            'first_return_at' => new \Zend_Db_Expr('UTC_TIMESTAMP()')
        ], $this->match($storeId, $campaignId, $revision, $customerId, $quoteId) + [
            'first_return_at IS NULL', 'first_submission_at IS NOT NULL'
        ]);
    }

    public function find(array $key, bool $lock = false): ?array
    {
        $db = $this->storage->db();
        $query = $db->select()->from($this->table(self::ASSIGNMENT));
        foreach ($key as $column => $value) {
            $query->where($db->quoteIdentifier($column) . ' = ?', $value);
        }
        return $db->fetchRow($query->forUpdate($lock)) ?: null;
    }

    private function key(int $storeId, int $campaignId, int $revision, int $customerId): array
    {
        return ['store_id' => $storeId, 'campaign_id' => $campaignId, 'revision' => $revision,
            'customer_id' => $customerId];
    }

    private function match(int $storeId, int $campaignId, int $revision, int $customerId, int $quoteId): array
    {
        $conditions = [];
        foreach ($this->key($storeId, $campaignId, $revision, $customerId)
            + ['quote_id' => $quoteId, 'arm' => 'treatment'] as $column => $value) {
            $conditions[$column . ' = ?'] = $value;
        }
        return $conditions + ['UTC_TIMESTAMP() < window_end'];
    }

    private function table(string $name): string
    {
        return $this->resources->getTableName($name);
    }
}
