<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

use Magento\Framework\Encryption\EncryptorInterface;

class Enrollment
{
    public const POLICY = 'recovery-channel-v1';
    public const TTL = 900;
    private const MAX_GUESSES = 5;

    public function __construct(
        private readonly Registry $registry,
        private readonly Gateway $gateway,
        private readonly Settings $settings,
        private readonly OptionalModules $optional,
        private readonly EncryptorInterface $encryptor,
        private readonly Quota $quota
    ) {
    }

    public function options(int $store, int $customer): array
    {
        if (!$this->registry->customer($store, $customer)) {
            return [];
        }
        $options = [];
        foreach (Settings::RELAYS as $channel) {
            $row = $this->registry->permission($store, $customer, $channel);
            $route = $this->settings->route($store, $channel);
            $current = $route && $row && $row['route_key'] === $route['route_key']
                && $row['policy_version'] === self::POLICY;
            $options[$channel] = [
                'available' => $route !== null,
                'provider' => $route['provider'] ?? '',
                'public_key' => $route['config']['public_key'] ?? '',
                'withdrawable' => (bool)$row,
                'verified' => $current && $row['status'] === 'verified',
                'pending' => $current && $row['status'] === 'pending' && (int)$row['expires_at'] > time()
            ];
        }
        return $options;
    }

    public function request(int $store, int $customer, string $channel, string $destination): bool
    {
        $route = $this->settings->route($store, $channel);
        $endpoint = $route ? Protocol::endpoint($channel, $destination, $route['provider']) : null;
        $receipt = $this->optional->consentReceipt($store);
        if (!$endpoint || !$route || $receipt === null) {
            return false;
        }
        $endpointKey = $this->registry->endpointKey($channel, $endpoint);
        return $this->registry->locked($customer, function (bool $exists) use (
            $store,
            $customer,
            $channel,
            $endpoint,
            $endpointKey,
            $route,
            $receipt
        ): bool {
            if (!$exists || !$this->registry->customer($store, $customer)
                || $this->gateway->blocked($customer, $channel, $endpointKey)
            ) {
                return false;
            }
            $now = time();
            $old = $this->registry->permission($store, $customer, $channel);
            if (($old && $old['status'] === 'pending' && (int)$old['requested_at'] + 120 > $now)
                || !$this->quota->enrollment($customer, $endpointKey, $now)
            ) {
                return false;
            }
            $revision = bin2hex(random_bytes(24));
            $code = strtoupper(bin2hex(random_bytes(5)));
            $permission = [
                'store_id' => $store,
                'customer_id' => $customer,
                'channel' => $channel,
                'status' => 'pending',
                'endpoint' => $this->encryptor->encrypt($endpoint),
                'endpoint_key' => $endpointKey,
                'route_key' => $route['route_key'],
                'revision' => $revision,
                'challenge_key' => $this->registry->challengeKey($revision, $code),
                'requested_at' => $now,
                'expires_at' => $now + self::TTL,
                'verified_at' => 0,
                'guesses' => 0,
                'policy_version' => self::POLICY,
                'consent_receipt' => $receipt !== '' ? $this->encryptor->encrypt($receipt) : null
            ];
            $this->registry->db()->insertOnDuplicate($this->registry->table('permission'), $permission);
            $this->registry->queue([
                'dispatch_id' => hash('sha256', 'verification:' . $revision),
                'store_id' => $store,
                'customer_id' => $customer,
                'channel' => $channel,
                'purpose' => 'verification',
                'provider' => $route['provider'],
                'revision' => $revision,
                'endpoint_key' => $endpointKey,
                'payload' => $this->encryptor->encrypt(json_encode(['code' => $code], JSON_THROW_ON_ERROR)),
                'due_at' => $now,
                'expires_at' => $now + self::TTL
            ]);
            return true;
        });
    }

    public function confirm(int $store, int $customer, string $channel, string $code): bool
    {
        $code = strtoupper(trim($code));
        if (!preg_match('/\A[A-F0-9]{10}\z/D', $code) || !$this->settings->route($store, $channel)) {
            return false;
        }
        return $this->registry->locked($customer, function (bool $exists) use ($store, $customer, $channel, $code): bool {
            $row = $this->registry->permission($store, $customer, $channel);
            $route = $this->settings->route($store, $channel);
            if (!$exists || !$route || !$row || $row['status'] !== 'pending' || !$this->registry->customer($store, $customer)
                || (int)$row['expires_at'] <= time() || (int)$row['guesses'] >= self::MAX_GUESSES
                || $row['route_key'] !== $route['route_key'] || $row['policy_version'] !== self::POLICY
                || $this->gateway->blocked($customer, $channel, $row['endpoint_key'])
                || !$this->receiptAllows($store, $row)
            ) {
                return false;
            }
            $job = $this->registry->job(hash('sha256', 'verification:' . $row['revision']));
            if (!$job || !in_array($job['status'], ['submitted', 'delivered', 'unknown', 'sending'], true)) {
                return false;
            }
            $where = ['store_id = ?' => $store, 'customer_id = ?' => $customer, 'channel = ?' => $channel];
            if (!hash_equals($row['challenge_key'], $this->registry->challengeKey($row['revision'], $code))) {
                $this->registry->db()->update($this->registry->table('permission'), ['guesses' => (int)$row['guesses'] + 1], $where);
                return false;
            }
            $this->registry->db()->update($this->registry->table('permission'), [
                'status' => 'verified', 'challenge_key' => null, 'expires_at' => 0, 'verified_at' => time()
            ], $where);
            return true;
        });
    }

    public function revoke(int $store, int $customer, string $channel): void
    {
        if (in_array($channel, Settings::RELAYS, true)) {
            $this->registry->locked($customer, function (bool $exists) use ($store, $customer, $channel): void {
                if ($exists) {
                    $where = ['store_id = ?' => $store, 'customer_id = ?' => $customer, 'channel = ?' => $channel];
                    $this->registry->db()->delete($this->registry->table('permission'), $where);
                    $this->registry->db()->update($this->registry->table('job'), [
                        'status' => 'suppressed', 'reason' => 'permission_changed', 'payload' => null, 'accounting' => Accounting::terminal(),
                        'updated_at' => gmdate('Y-m-d H:i:s')
                    ], $where + ['status = ?' => 'queued']);
                }
            });
        }
    }

    public function receiptAllows(int $store, array $row): bool
    {
        $receipt = $row['consent_receipt'] ? $this->encryptor->decrypt($row['consent_receipt']) : null;
        return $this->optional->permits($store, $receipt);
    }
}
