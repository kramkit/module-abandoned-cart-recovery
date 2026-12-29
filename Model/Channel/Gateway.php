<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

use Magento\Framework\Encryption\EncryptorInterface;

class Gateway
{
    public function __construct(
        private readonly Registry $registry,
        private readonly Settings $settings,
        private readonly EncryptorInterface $encryptor,
        private readonly OptionalModules $optional
    ) {
    }

    public function allows(int $storeId, int $customerId, string $channel): bool
    {
        if (!$customerId || !$storeId
            || !($customer = $this->registry->customer($storeId, $customerId))
        ) {
            return false;
        }
        if ($channel === 'email') {
            $email = $this->normalizeEmail($customer['email']);
            return $this->settings->owns($storeId, $channel) && $email !== null
                && !$this->blocked($customerId, $channel, $this->registry->endpointKey('email', $email));
        }
        $route = $this->settings->route($storeId, $channel);
        $permission = $this->registry->permission($storeId, $customerId, $channel);
        return $route && $permission && $permission['status'] === 'verified'
            && $permission['route_key'] === $route['route_key'] && $permission['policy_version'] === Enrollment::POLICY
            && !$this->blocked($customerId, $channel, $permission['endpoint_key'])
            && $this->optional->permits(
                $storeId,
                $permission['consent_receipt'] ? $this->encryptor->decrypt($permission['consent_receipt']) : null
            );
    }

    public function send(
        int $storeId,
        int $customerId,
        string $channel,
        string $deliveryKey,
        string $text,
        string $returnUrl,
        string $unsubscribeUrl
    ): string {
        if (!in_array($channel, Settings::RELAYS, true) || !preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/D', $deliveryKey)
            || !Protocol::message($text, $returnUrl, $unsubscribeUrl)
        ) {
            return 'failed';
        }
        $dispatchId = hash('sha256', 'campaign:' . $deliveryKey);
        return $this->registry->locked($customerId, function (bool $exists) use (
            $storeId,
            $customerId,
            $channel,
            $deliveryKey,
            $dispatchId,
            $text,
            $returnUrl,
            $unsubscribeUrl
        ): string {
            if ($job = $this->registry->job($dispatchId)) {
                if ((int)$job['store_id'] !== $storeId || (int)$job['customer_id'] !== $customerId
                    || $job['channel'] !== $channel
                ) {
                    return 'failed';
                }
                return match ($job['status']) {
                    'dead' => 'failed',
                    'unknown' => 'unknown',
                    'suppressed', 'bounced', 'opted_out' => 'suppressed',
                    default => 'submitted'
                };
            }
            if (!$exists || !$this->allows($storeId, $customerId, $channel)) {
                return 'suppressed';
            }
            $permission = $this->registry->permission($storeId, $customerId, $channel);
            $route = $this->settings->route($storeId, $channel);
            if (!$route || !$permission || $permission['route_key'] !== $route['route_key']) {
                return 'suppressed';
            }
            $this->registry->queue([
                'provider' => $route['provider'],
                'dispatch_id' => $dispatchId,
                'delivery_key' => $deliveryKey,
                'store_id' => $storeId,
                'customer_id' => $customerId,
                'channel' => $channel,
                'purpose' => 'campaign',
                'revision' => $permission['revision'],
                'endpoint_key' => $permission['endpoint_key'],
                'payload' => $this->encryptor->encrypt(json_encode([
                    'text' => $text, 'return_url' => $returnUrl, 'unsubscribe_url' => $unsubscribeUrl
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
                'due_at' => time(),
                'expires_at' => time() + 86400
            ]);
            return 'submitted';
        });
    }

    /** Permanently stop marketing for this Magento account at every store. */
    public function suppress(int $customerId): void
    {
        $this->registry->locked($customerId, function (bool $exists) use ($customerId): void {
            if (!$exists) {
                return;
            }
            $this->registry->block($this->registry->accountKey($customerId), 'opt_out');
            $this->registry->db()->delete($this->registry->table('permission'), ['customer_id = ?' => $customerId]);
            $this->registry->db()->update($this->registry->table('job'), [
                'status' => 'suppressed',
                'reason' => 'opt_out',
                'payload' => null, 'accounting' => Accounting::terminal(),
                'updated_at' => gmdate('Y-m-d H:i:s')
            ], ['customer_id = ?' => $customerId, 'status = ?' => 'queued']);
        });
    }

    /** Trusted local mail infrastructure can record hard-bounce, suppression or opt-out for an email address. */
    public function blockEmail(string $email, string $reason = 'hard_bounce'): void
    {
        $email = $this->normalizeEmail($email);
        if ($email === null || !in_array($reason, ['hard_bounce', 'suppressed', 'opt_out'], true)) {
            throw new \InvalidArgumentException('Invalid email suppression.');
        }
        $this->registry->block($this->registry->endpointKey('email', $email), $reason);
        if ($reason === 'hard_bounce') {
            $this->registry->block($this->registry->endpointKey('service_email', $email), $reason);
        }
    }

    /** Individually requested service mail honors address-level hard bounces. */
    public function emailAllowed(int $storeId, string $email): bool
    {
        $email = $this->normalizeEmail($email);
        return $storeId > 0 && $email !== null
            && !$this->registry->blocked([$this->registry->endpointKey('service_email', $email)]);
    }

    public function blocked(int $customer, string $channel, string $endpointKey): bool
    {
        return $this->registry->blocked([
            $this->registry->accountKey($customer),
            $this->registry->accountKey($customer, $channel),
            $endpointKey
        ]);
    }

    private function normalizeEmail(string $email): ?string
    {
        $email = trim($email);
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : null;
    }
}
