<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

use KramKit\AbandonedCartRecovery\Model\Channel\Gateway;
use Magento\Customer\Model\Config\Share;

class Permissions
{
    public const VERSION = '2026-01';
    private const SOURCES = ['cart', 'headless'];

    public function __construct(
        private readonly Repository $repo,
        private readonly Signatures $signatures,
        private readonly Share $share,
        private readonly Gateway $gateway
    ) {
    }

    public function form(int $quoteId, int $customerId, int $storeId): ?array
    {
        $email = $this->email($customerId, $storeId);
        if (!$email || !$this->ownsCart($quoteId, $customerId, $storeId)) {
            return null;
        }
        $key = $this->signatures->recipient($email);
        $row = $this->consent($storeId, $customerId);
        if (!$row && !$this->repo->hasCampaign($storeId)) {
            return null;
        }
        $operation = $row && $this->valid($row, $key) ? 'withdraw' : 'allow';
        $permanent = (bool)($this->repo->row('recipient', 'recipient_key', $key)['opted_out_at'] ?? null);
        return [
            'operation' => $operation, 'permanent' => $permanent,
            'signature' => $this->formSignature($quoteId, $customerId, $storeId, $key, $operation, $row),
            'version' => self::VERSION,
        ];
    }

    public function change(
        int $quoteId,
        int $customerId,
        int $storeId,
        string $operation,
        string $signature,
        string $source = 'cart'
    ): string {
        if (!in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException('Unknown marketing consent source.');
        }
        return $this->repo->transaction(function () use (
            $quoteId, $customerId, $storeId, $operation, $signature, $source
        ): string {
            $db = $this->repo->db();
            $db->fetchOne($db->select()->from($this->repo->native('quote'), 'entity_id')
                ->where('entity_id = ?', $quoteId)->forUpdate(true));
            $email = $this->email($customerId, $storeId);
            if (!$email || !$this->ownsCart($quoteId, $customerId, $storeId)) {
                throw new \DomainException('Marketing choices require an eligible signed-in cart.');
            }
            $key = $this->signatures->recipient($email);
            $recipient = $this->repo->lockRecipient($key);
            $row = $this->consent($storeId, $customerId, true);
            $expected = $row && $this->valid($row, $key) ? 'withdraw' : 'allow';
            if ($recipient['opted_out_at'] || (!$row && !$this->repo->hasCampaign($storeId)) || $operation !== $expected
                || !hash_equals($this->formSignature($quoteId, $customerId, $storeId, $key, $expected, $row), $signature)
            ) {
                throw new \DomainException('This marketing choice has changed. Refresh the cart and try again.');
            }
            $data = [
                'store_id' => $storeId, 'customer_id' => $customerId, 'recipient_key' => $key,
                'revision' => (int)($row['revision'] ?? 0) + 1, 'consent_version' => self::VERSION,
                'decision' => $operation === 'allow' ? 'allowed' : 'withdrawn',
                'source' => $source, 'changed_at' => Repository::utc(),
            ];
            $db->insertOnDuplicate($this->repo->table('consent'), $data, [
                'recipient_key', 'revision', 'consent_version', 'decision', 'source', 'changed_at',
            ]);
            $db->insert($this->repo->table('consent_event'), $data);
            return $data['decision'];
        });
    }

    public function current(int $storeId, int $customerId): ?array
    {
        $email = $this->email($customerId, $storeId);
        $row = $this->consent($storeId, $customerId);
        if (!$email || !$row) {
            return null;
        }
        $key = $this->signatures->recipient($email);
        if (!$this->valid($row, $key) || !empty($this->repo->row('recipient', 'recipient_key', $key)['opted_out_at'])) {
            return null;
        }
        return $row;
    }

    public function email(int $customerId, int $storeId): ?string
    {
        if ($customerId < 1 || $storeId < 1) {
            return null;
        }
        $db = $this->repo->db();
        $select = $db->select()->from(['c' => $this->repo->native('customer_entity')], 'email')
            ->join(['s' => $this->repo->native('store')], 's.store_id = ' . $storeId, [])
            ->where('c.entity_id = ?', $customerId)->where('s.is_active = 1')
            ->where('c.is_active = 1')->where('c.confirmation IS NULL OR c.confirmation = ?', '');
        if ($this->share->isWebsiteScope()) {
            $select->where('c.website_id = s.website_id');
        }
        $email = $db->fetchOne($select);
        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public function knownToken(int $storeId, string $token): bool
    {
        $key = $this->signatures->identify('unsubscribe', $storeId, $token);
        return $key !== null && $this->repo->row('recipient', 'recipient_key', $key) !== null;
    }

    public function unsubscribe(int $storeId, string $token): bool
    {
        $key = $this->signatures->identify('unsubscribe', $storeId, $token);
        if ($key === null) {
            return false;
        }
        return $this->repo->transaction(function () use ($key): bool {
            $recipient = $this->repo->row('recipient', 'recipient_key', $key, true);
            if (!$recipient) {
                return false;
            }
            if (!$recipient['opted_out_at']) {
                $db = $this->repo->db();
                $db->update($this->repo->table('recipient'), ['opted_out_at' => Repository::utc()], [
                    'recipient_key = ?' => $key,
                ]);
                $accounts = $db->fetchCol($db->select()->distinct()
                    ->from($this->repo->table('consent_event'), 'customer_id')->where('recipient_key = ?', $key));
                sort($accounts, SORT_NUMERIC);
                foreach ($accounts as $accountId) {
                    $this->gateway->suppress((int)$accountId);
                }
            }
            return true;
        });
    }

    private function consent(int $storeId, int $customerId, bool $lock = false): ?array
    {
        $db = $this->repo->db();
        $row = $db->fetchRow($db->select()->from($this->repo->table('consent'))
            ->where('store_id = ?', $storeId)->where('customer_id = ?', $customerId)->forUpdate($lock));
        return $row ?: null;
    }

    private function valid(array $row, string $key): bool
    {
        return $row['decision'] === 'allowed' && $row['consent_version'] === self::VERSION
            && hash_equals($row['recipient_key'], $key);
    }

    private function ownsCart(int $quoteId, int $customerId, int $storeId): bool
    {
        $db = $this->repo->db();
        return (bool)$db->fetchOne($db->select()->from($this->repo->native('quote'), 'entity_id')
            ->where('entity_id = ?', $quoteId)->where('customer_id = ?', $customerId)->where('store_id = ?', $storeId)
            ->where('is_active = 1 AND customer_is_guest = 0'));
    }

    private function formSignature(
        int $quoteId,
        int $customerId,
        int $storeId,
        string $key,
        string $operation,
        ?array $row
    ): string {
        return $this->signatures->sign('consent-form', (string)$quoteId, (string)$customerId, (string)$storeId,
            $key, $operation, self::VERSION, (string)($row['revision'] ?? 0));
    }
}
