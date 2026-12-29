<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\GuestSeries;

use KramKit\AbandonedCartRecovery\Model\Campaign\{Repository, Signatures};
use KramKit\AbandonedCartRecovery\Model\Guest\Records as ServiceRecords;
use KramKit\AbandonedCartRecovery\Model\{Policy, Storage};
use Magento\Framework\Encryption\EncryptorInterface;
use Psr\Log\LoggerInterface;

class Workflow
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Eligibility $eligible,
        private readonly Records $records,
        private readonly Storage $storage,
        private readonly ServiceRecords $service,
        private readonly Signatures $signatures,
        private readonly EncryptorInterface $encryptor,
        private readonly Mailer $mailer,
        private readonly LoggerInterface $logger
    ) {
    }

    public function offer(int $id, int $store): ?array
    {
        if (!$id) {
            return null;
        }
        $row = $this->records->row($id);
        if ($row && in_array($row['status'], ['verify', 'pending', 'sending'], true)
            && (int)$row['store_id'] === $store && $row['expires_at'] > Repository::utc()
        ) {
            return ['action' => 'withdraw', 'proof' => $this->withdrawProof($row)];
        }
        $settings = $this->settings->get($store);
        if (!$settings || !$this->service->validCart($this->storage->cart($id), $store)
            || ($row && $row['expires_at'] > Repository::utc())
        ) {
            return null;
        }
        try {
            return [
                'action' => 'request', 'proof' => $this->requestProof($id, $settings['key'], $this->eligible->cartKey($id, $store)),
                'count' => count($settings['delays']),
            ];
        } catch (\DomainException) {
            return null;
        }
    }

    /** Return no address-specific result for throttled, suppressed and accepted requests. */
    public function request(int $id, int $store, string $email, string $ip, string $proof, bool $agree): void
    {
        $email = trim($email);
        if (!$id || !$agree || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException();
        }
        $emailKey = $this->service->emailKey($email);
        $recipient = $this->signatures->recipient($email);
        if (!$this->service->throttle('series-ip', $ip, 10, 3600)
            || !$this->service->throttle('series-quote', (string)$id, 3, 86400)
            || !$this->service->throttle('series-email', $recipient, 3, 86400)
        ) {
            return;
        }
        $code = bin2hex(random_bytes(32));
        $data = $this->records->locked($id, $emailKey, $recipient, function (?array $cart, ?array $old, bool $blocked) use (
            $id, $store, $email, $emailKey, $recipient, $proof, $code
        ): ?array {
            $settings = $this->settings->get($store);
            $now = time();
            if (!$settings || !$this->service->validCart($cart, $store)) {
                throw new \DomainException();
            }
            $cartKey = $this->eligible->cartKey($id, $store);
            if (!hash_equals($this->requestProof($id, $settings['key'], $cartKey), $proof)) {
                throw new \DomainException();
            }
            if ($blocked || ($old && $old['expires_at'] > Repository::utc($now))) {
                return null;
            }
            $db = $this->storage->db();
            if ($db->fetchOne($db->select()->from($this->records->table(), 'quote_id')->where('recipient_key = ?', $recipient)
                ->where('expires_at > ?', Repository::utc($now))->where('status IN (?)', ['verify', 'pending', 'sending', 'complete'])
                ->limit(1))
                || $db->fetchOne($db->select()->from($this->records->table(Records::CONTACT), 'quote_id')
                    ->where('quote_id = ?', $id)->limit(1))
            ) {
                return null;
            }
            $data = [
                'quote_id' => $id, 'store_id' => $store, 'recipient_key' => $recipient, 'email_key' => $emailKey,
                'address_cipher' => $this->encryptor->encrypt($email), 'cart_key' => $cartKey,
                'policy_key' => $settings['key'], 'verify_key' => hash('sha256', $code), 'grant_key' => null,
                'step' => 0, 'status' => 'verify', 'requested_at' => Repository::utc($now),
                'verified_at' => null, 'due_at' => null, 'expires_at' => Repository::utc($now + 86400),
            ];
            if (!$this->eligible->current($cart, $data, $email)) {
                return null;
            }
            $db->insertOnDuplicate($this->records->table(), $data);
            return $data;
        });
        if (!$data) {
            return;
        }
        try {
            $this->mailer->send($data, $email, $code, null, function () use ($data, $id, $email): bool {
                return $this->records->locked($id, $data['email_key'], $data['recipient_key'],
                    fn (?array $cart, ?array $row, bool $blocked): bool => !$blocked && $row
                        && $row['status'] === 'verify' && $row['verify_key'] === $data['verify_key']
                        && $this->eligible->current($cart, $row, $email));
            });
        } catch (\Throwable $error) {
            $this->logger->error('Guest cart marketing verification handoff could not be confirmed.', ['type' => $error::class]);
        }
    }

    public function confirm(string $code, int $store): void
    {
        $id = $this->records->find($code, $store, 'verify_key');
        $old = $this->records->row($id) ?? throw new \DomainException();
        $valid = $this->records->locked($id, $old['email_key'], $old['recipient_key'],
            function (?array $cart, ?array $row, bool $blocked) use ($id, $store, $code): bool {
                if (!$row || $row['status'] !== 'verify' || !hash_equals((string)$row['verify_key'], hash('sha256', $code))) {
                    return false;
                }
                $settings = $this->settings->get($store);
                $email = $this->eligible->address($row);
                if ($blocked || !$settings || !$email || !$this->eligible->current($cart, $row, $email)) {
                    $this->records->close($id, 'closed');
                    return false;
                }
                $now = time();
                $this->records->update($id, [
                    'status' => 'pending', 'verify_key' => null, 'verified_at' => Repository::utc($now),
                    'due_at' => Repository::utc($now + $settings['delays'][0] * 60),
                    'expires_at' => Repository::utc($now + Policy::LIFETIME),
                ]);
                return true;
            });
        if (!$valid) {
            throw new \DomainException();
        }
    }

    public function withdraw(int $id, int $store, string $proof): void
    {
        $old = $this->records->row($id) ?? throw new \DomainException();
        $this->records->locked($id, $old['email_key'], $old['recipient_key'],
            function (?array $cart, ?array $row) use ($id, $store, $proof): void {
                if (!$row || !$cart || $cart['customer_id'] || (int)$cart['store_id'] !== $store
                    || (int)$row['store_id'] !== $store || !hash_equals($this->withdrawProof($row), $proof)
                ) {
                    throw new \DomainException();
                }
                $this->records->close($id, 'withdrawn');
            });
    }

    private function withdrawProof(array $row): string
    {
        return $this->signatures->sign('guest-series-withdraw', (string)$row['quote_id'], (string)$row['store_id'],
            $row['recipient_key'], $row['requested_at']);
    }

    private function requestProof(int $id, string $policyKey, string $cartKey): string
    {
        return $this->signatures->sign('guest-series-request', (string)$id, $policyKey, $cartKey);
    }
}
