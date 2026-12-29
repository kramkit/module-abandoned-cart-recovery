<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

use KramKit\AbandonedCartRecovery\Model\Campaign\DeliveryGuard;
use Magento\Framework\Encryption\EncryptorInterface;

class Worker
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly Registry $registry,
        private readonly Settings $settings,
        private readonly Gateway $gateway,
        private readonly Enrollment $enrollment,
        private readonly Quota $quota,
        private readonly Transport $transport,
        private readonly EncryptorInterface $encryptor,
        private readonly OptionalModules $optional,
        private readonly DeliveryGuard $campaign,
        private readonly Direct\Sender $direct
    ) {
    }

    public function dispatch(string $id): void
    {
        $job = $this->registry->job($id);
        if (!$job || $job['status'] !== 'queued' || (int)$job['due_at'] > time()) {
            return;
        }
        $claim = $this->claim((int)$job['customer_id'], $id);
        if (!$claim) {
            return;
        }

        $route = $claim['route'];
        $job = $claim['job'];
        try {
            if ($route['provider'] === 'relay') {
                $body = json_encode($claim['payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $response = $this->transport->post($route['endpoint'], $route['secret'], $id, $body);
            } else {
                $response = $this->direct->send($route, ['expires_at' => (int)$job['expires_at']] + $claim['payload']);
            }
        } catch (\UnexpectedValueException) {
            $this->close($job, 'dead', $job['provider'] === 'relay' ? 'invalid_relay' : 'invalid_provider');
            return;
        } catch (\Throwable) {
            $this->close($job, 'unknown', 'ambiguous_transport');
            return;
        }

        $status = $response['status'];
        if ($status >= 200 && $status < 300) {
            $this->close($job, 'submitted', 'provider_accepted');
        } elseif ($status === 429) {
            $retryAt = Protocol::retryAt($response['retry_after'], time());
            $this->quota->coolDown($claim['route'], $retryAt);
            if ((int)$job['attempts'] >= self::MAX_ATTEMPTS || $retryAt >= (int)$job['expires_at']) {
                $this->close($job, 'dead', 'provider_rate_limit');
            } else {
                $this->registry->changeJob($id, 'sending', [
                    'status' => 'queued', 'reason' => 'provider_rate_limit', 'due_at' => $retryAt
                ]);
            }
        } elseif ($job['provider'] === 'twilio' && ($response['opt_out'] ?? false)) {
            $this->registry->block($job['endpoint_key'], 'opt_out');
            $this->removeDestination($job);
            $this->close($job, 'opted_out', 'provider_opt_out');
        } elseif ($status === 410 && in_array($job['provider'], ['webpush', 'firebase'], true)) {
            $this->removeDestination($job);
            $this->close($job, 'dead', 'subscription_expired');
        } elseif ($status >= 400 && $status < 500 && !in_array($status, [408, 409, 425], true)) {
            $reason = Direct\Rejection::reason($job['provider'], $status, $response['error_code'] ?? null);
            $this->close($job, 'dead', $reason);
        } else {
            $this->close($job, 'unknown', 'ambiguous_response');
        }
    }

    private function claim(int $customer, string $id): ?array
    {
        return $this->registry->locked($customer, function (bool $exists) use ($customer, $id): ?array {
            $job = $this->registry->job($id, true);
            $now = time();
            if (!$job || $job['status'] !== 'queued' || (int)$job['due_at'] > $now) {
                return null;
            }
            if ((int)$job['expires_at'] <= $now) {
                return $this->stop($id, 'dead', 'expired');
            }
            $store = (int)$job['store_id'];
            $channel = $job['channel'];
            $route = $this->settings->route($store, $channel);
            $permission = $this->registry->permission($store, $customer, $channel);
            if (!$exists || !$route || $route['provider'] !== $job['provider'] || !$permission || $permission['revision'] !== $job['revision']
                || $permission['route_key'] !== $route['route_key'] || $permission['policy_version'] !== Enrollment::POLICY
                || $this->gateway->blocked($customer, $channel, $job['endpoint_key'])
                || !$this->registry->customer($store, $customer)
            ) {
                return $this->stop($id, 'suppressed', 'eligibility_changed');
            }
            if ($job['purpose'] === 'campaign') {
                if (!$this->gateway->allows($store, $customer, $channel)) {
                    return $this->stop($id, 'suppressed', 'permission_changed');
                }
                $decision = $this->campaign->decision($store, $customer, $job['delivery_key']);
                if ($decision === 'wait') {
                    return $this->defer($job, $now + 300, 'campaign_wait');
                }
                if ($decision !== 'allow') {
                    return $this->stop($id, 'suppressed', 'campaign_changed');
                }
            } elseif ($permission['status'] !== 'pending' || (int)$permission['expires_at'] <= $now
                || !$this->enrollment->receiptAllows($store, $permission)
            ) {
                return $this->stop($id, 'suppressed', 'permission_changed');
            }
            try {
                $payload = $this->payload($job, $permission);
            } catch (\Throwable) {
                return $this->stop($id, 'dead', 'invalid_payload');
            }
            $retryAt = $this->quota->reserve($route, $store, $channel, $now);
            if ($retryAt) {
                return $this->defer($job, $retryAt, 'quota_wait');
            }
            $attempts = (int)$job['attempts'] + 1;
            if (!$this->registry->changeJob($id, 'queued', ['status' => 'sending', 'attempts' => $attempts])) {
                throw new \LogicException('The channel attempt could not be claimed.');
            }
            $job['attempts'] = $attempts;
            return ['route' => $route, 'payload' => $payload, 'job' => $job];
        });
    }

    private function payload(array $job, array $permission): array
    {
        $data = json_decode($this->encryptor->decrypt((string)$job['payload']), true, 4, JSON_THROW_ON_ERROR);
        $endpoint = $this->encryptor->decrypt($permission['endpoint']);
        if (!is_array($data) || Protocol::endpoint($job['channel'], $endpoint, $job['provider']) !== $endpoint
            || $this->registry->endpointKey($job['channel'], $endpoint) !== $job['endpoint_key']
        ) {
            throw new \UnexpectedValueException('The pending channel payload is invalid.');
        }
        return [
            'version' => 1,
            'dispatch_id' => $job['dispatch_id'],
            'store_id' => (int)$job['store_id'],
            'channel' => $job['channel'],
            'purpose' => $job['purpose'],
            'destination' => $endpoint
        ] + $data;
    }

    private function removeDestination(array $job): void
    {
        $this->registry->locked((int)$job['customer_id'], function (bool $exists) use ($job): void {
            if ($exists) {
                // A shopper may have enrolled a new device while the provider was responding.
                $this->registry->db()->delete($this->registry->table('permission'), [
                    'store_id = ?' => $job['store_id'], 'customer_id = ?' => $job['customer_id'],
                    'channel = ?' => $job['channel'], 'revision = ?' => $job['revision']
                ]);
            }
        });
    }

    private function defer(array $job, int $when, string $reason): null
    {
        if ($when >= (int)$job['expires_at']) {
            return $this->stop($job['dispatch_id'], 'dead', $reason);
        }
        $this->registry->changeJob($job['dispatch_id'], 'queued', ['due_at' => $when, 'reason' => $reason]);
        return null;
    }

    private function stop(string $id, string $status, string $reason): null
    {
        $this->registry->changeJob($id, 'queued', [
            'status' => $status, 'reason' => $reason, 'payload' => null, 'accounting' => Accounting::terminal()
        ]);
        return null;
    }

    private function close(array $job, string $status, string $reason): void
    {
        if ($this->registry->changeJob($job['dispatch_id'], 'sending', [
            'status' => $status, 'reason' => $reason, 'payload' => null,
            'accounting' => $status === 'submitted' ? Accounting::accepted() : Accounting::terminal()
        ])) {
            $this->optional->publish((int)$job['store_id'], $job['channel'], $status);
        } elseif ($status === 'submitted') {
            // Signed feedback can arrive before the HTTP response.
            $this->registry->db()->update(
                $this->registry->table('job'),
                ['accounting' => Accounting::accepted()],
                ['dispatch_id = ?' => $job['dispatch_id']]
            );
        }
    }
}
