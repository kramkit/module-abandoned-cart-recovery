<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Guest;

use KramKit\AbandonedCartRecovery\Model\{Config, Mailer, Policy, Storage};
use KramKit\AbandonedCartRecovery\Model\Channel\Gateway;
use Magento\Framework\Encryption\EncryptorInterface;
use Psr\Log\LoggerInterface;

class Workflow
{
    public function __construct(
        private readonly Storage $storage,
        private readonly Records $records,
        private readonly Config $config,
        private readonly EncryptorInterface $encryptor,
        private readonly Mailer $mailer,
        private readonly Gateway $gateway,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Identical public response for throttled, suppressed and accepted addresses. */
    public function request(int $id, int $store, string $email, string $ip, int $minutes, bool $consent): void
    {
        $email = trim($email);
        if (!$consent || !$id || !$this->config->guests($store) || $this->config->mode($store) !== Config::LIVE
            || $minutes !== $this->config->delayMinutes($store) || strlen($email) > 254
            || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException();
        }
        $key = $this->records->emailKey($email);
        if (!$this->records->throttle('ip', $ip, 10, 3600)
            || !$this->records->throttle('quote', (string)$id, 3, 86400)
            || !$this->records->throttle('email', $key, 3, 86400)
            || $this->records->blocked($key) || !$this->gateway->emailAllowed($store, $email)) {
            return;
        }
        $code = bin2hex(random_bytes(32));
        $stop = $this->records->stopCode($id, $store, $key);
        $prepared = $this->storage->locked($id, function ($cart) use ($store, $id, $email, $minutes, $key, $code, $stop) {
            $this->records->lockRecipient($key);
            if ($this->records->blocked($key, true)) {
                return false;
            }
            $old = $this->records->row($id, true);
            if (!$this->records->validCart($cart, $store) || ($cart['customer_email']
                && !hash_equals($key, $this->records->emailKey($cart['customer_email'])))
                || ($old && $old['expires_at'] > gmdate('Y-m-d H:i:s'))
                || !$this->records->lines($id)) {
                return false;
            }
            $this->storage->db()->insertOnDuplicate($this->records->table(), [
                'quote_id' => $id, 'store_id' => $store, 'status' => 'verify', 'email_key' => $key,
                'address_cipher' => $this->encryptor->encrypt($email), 'cart_key' => $this->records->fingerprint($id),
                'grant_key' => hash('sha256', $code), 'stop_key' => hash('sha256', $stop),
                'delay_minutes' => $minutes, 'requested_at' => gmdate('Y-m-d H:i:s'),
                'verified_at' => null, 'due_at' => null, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400)
            ]);
            return true;
        });
        if ($prepared) {
            try {
                $this->mailer->guest($store, $email, true, $code, $stop, function () use ($id, $code, $store, $email) {
                    $row = $this->records->row($id);
                    return $row && $row['status'] === 'verify' && $row['grant_key'] === hash('sha256', $code)
                        && $this->records->current($this->storage->cart($id), $row)
                        && $this->gateway->emailAllowed($store, $email);
                });
            } catch (\Throwable $error) {
                $this->logger->error('Guest confirmation mail could not be confirmed.', ['type' => $error::class]);
            }
        }
    }

    public function confirm(string $code, int $store): void
    {
        $id = $this->records->find($code, $store);
        $this->storage->locked($id, function ($cart) use ($id, $code, $store) {
            $row = $this->records->row($id, true);
            if (!$row || $row['status'] !== 'verify' || (int)$row['store_id'] !== $store
                || !hash_equals($row['grant_key'], hash('sha256', $code)) || !$this->records->current($cart, $row)) {
                throw new \DomainException();
            }
            $now = time();
            $this->records->update($id, [
                'status' => 'pending', 'grant_key' => null, 'verified_at' => gmdate('Y-m-d H:i:s', $now),
                'due_at' => gmdate('Y-m-d H:i:s', $now + (int)$row['delay_minutes'] * 60),
                'expires_at' => gmdate('Y-m-d H:i:s', $now + Policy::LIFETIME)
            ]);
        });
    }

    public function erase(string $code, int $store): void
    {
        $id = $this->records->find($code, $store, true);
        $key = $this->records->row($id)['email_key'] ?? throw new \DomainException();
        $this->storage->locked($id, function () use ($id, $code, $store, $key) {
            $this->records->lockRecipient($key);
            $row = $this->records->row($id, true);
            if (!$row || $row['email_key'] !== $key || (int)$row['store_id'] !== $store || !hash_equals($row['stop_key'], hash('sha256', $code))) {
                throw new \DomainException();
            }
            $db = $this->storage->db();
            $db->insertOnDuplicate($this->records->table('guest_block'), ['email_key' => $row['email_key']]);
            $db->delete($this->records->table(), ['email_key = ?' => $row['email_key']]);
        });
    }

    public function cancel(int $id, int $store): void
    {
        $this->storage->locked($id, function ($cart) use ($id, $store) {
            if (!$cart || (int)$cart['store_id'] !== $store || $cart['customer_id']) {
                throw new \DomainException();
            }
            $this->storage->db()->delete($this->records->table(), [
                'quote_id = ?' => $id, 'store_id = ?' => $store, 'status IN (?)' => ['verify', 'pending']
            ]);
        });
    }

    public function deliver(int $id): void
    {
        $row = $this->records->row($id);
        if (!$row || $row['status'] !== 'pending' || !$row['verified_at'] || $row['due_at'] > gmdate('Y-m-d H:i:s')) {
            return;
        }
        $email = $this->encryptor->decrypt((string)$row['address_cipher']);
        $store = (int)$row['store_id'];
        $code = bin2hex(random_bytes(32));
        $stop = $this->records->stopCode($id, $store, $row['email_key']);
        $claim = function (bool $final) use ($row, $store, $id, $email, $code, $stop): bool {
            return $this->storage->locked($id, function ($cart) use ($row, $store, $id, $email, $code, $stop, $final) {
                $live = $this->records->row($id, true);
                if (!$live || $live['stop_key'] !== $row['stop_key'] || $live['status'] !== 'pending'
                    || $live['verified_at'] !== $row['verified_at'] || $live['cart_key'] !== $row['cart_key']) {
                    return false;
                }
                if (!$this->records->current($cart, $live) || !$email
                    || !hash_equals($row['email_key'], $this->records->emailKey($email))
                    || !$this->gateway->emailAllowed($store, $email)) {
                    $this->records->update($id, ['status' => 'closed', 'address_cipher' => null]);
                    return false;
                }
                $due = max(strtotime($cart['updated_at'] . ' UTC'), strtotime($live['verified_at'] . ' UTC'))
                    + (int)$live['delay_minutes'] * 60;
                if ($due > time()) {
                    $this->records->update($id, ['due_at' => gmdate('Y-m-d H:i:s', $due)]);
                    return false;
                }
                if ($final) {
                    $this->storage->db()->insert($this->records->table('handoff'), ['quote_id' => $id]);
                    $this->records->update($id, [
                        'status' => 'sending', 'due_at' => gmdate('Y-m-d H:i:s'),
                        'address_cipher' => null, 'grant_key' => hash('sha256', $code),
                        'stop_key' => hash('sha256', $stop), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 7 * 86400)
                    ]);
                }
                return true;
            });
        };
        if (!$claim(false)) {
            return;
        }
        $claimed = false;
        try {
            $this->mailer->guest($store, $email, false, $code, $stop, function () use ($claim, &$claimed) {
                return $claimed = $claim(true);
            });
            $status = 'submitted';
        } catch (\Throwable $error) {
            $this->logger->error('Guest reminder handoff failed.', ['type' => $error::class]);
            $status = $claimed ? 'unknown' : 'failed';
        }
        if ($claimed || $status === 'failed') {
            $this->storage->db()->update($this->records->table(), ['status' => $status, 'address_cipher' => null], [
                'quote_id = ?' => $id, 'status = ?' => $claimed ? 'sending' : 'pending',
                'stop_key = ?' => $claimed ? hash('sha256', $stop) : $row['stop_key']
            ]);
        }
    }
}
