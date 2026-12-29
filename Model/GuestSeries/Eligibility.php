<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\GuestSeries;

use KramKit\AbandonedCartRecovery\Model\Campaign\{Repository, Signatures};
use KramKit\AbandonedCartRecovery\Model\Catalog\Cart;
use KramKit\AbandonedCartRecovery\Model\Channel\Registry;
use KramKit\AbandonedCartRecovery\Model\Guest\Records as ServiceRecords;
use Magento\Framework\Encryption\EncryptorInterface;

class Eligibility
{
    public function __construct(
        private readonly Settings $settings,
        private readonly ServiceRecords $service,
        private readonly Signatures $signatures,
        private readonly Repository $campaign,
        private readonly Registry $channels,
        private readonly EncryptorInterface $encryptor,
        private readonly Cart $catalog
    ) {
    }

    public function cartKey(int $id, int $store, ?array $summary = null): string
    {
        $summary ??= $this->catalog->summary($id, $store, true);
        if (!$summary['allowed'] || !$summary['items']) {
            throw new \DomainException();
        }
        return $this->signatures->sign('guest-series-cart', $this->service->fingerprint($id), $summary['revision']);
    }

    public function address(array $row): ?string
    {
        if (!$row['address_cipher']) {
            return null;
        }
        $address = $this->encryptor->decrypt($row['address_cipher']);
        return hash_equals($row['recipient_key'], $this->signatures->recipient($address)) ? $address : null;
    }

    public function current(?array $cart, array $row, string $email, ?array $summary = null): bool
    {
        $store = (int)$row['store_id'];
        $id = (int)$row['quote_id'];
        $settings = $this->settings->get($store);
        if (!$settings || !$this->service->validCart($cart, $store) || !hash_equals($row['policy_key'], $settings['key'])
            || $row['expires_at'] <= Repository::utc()
            || !$this->addressAllowed($email, $row['email_key'], $row['recipient_key'])
            || ($cart['customer_email'] && !hash_equals($row['email_key'], $this->service->emailKey($cart['customer_email'])))
            || $this->excluded($row, $email)
        ) {
            return false;
        }
        try {
            return hash_equals($row['cart_key'], $this->cartKey($id, $store, $summary));
        } catch (\DomainException) {
            return false;
        }
    }

    private function addressAllowed(string $email, string $emailKey, string $recipient): bool
    {
        return !$this->service->blocked($emailKey)
            && empty($this->campaign->row('recipient', 'recipient_key', $recipient)['opted_out_at'])
            && !$this->channels->blocked([$this->channels->endpointKey('email', strtolower(trim($email)))]);
    }

    private function excluded(array $row, string $email): bool
    {
        $db = $this->campaign->db();
        return (bool)$db->fetchOne($db->select()->from($this->campaign->native('customer_entity'), 'entity_id')
            ->where('email = ?', $email)->limit(1))
            || (bool)$db->fetchOne($db->select()->from($this->campaign->native('sales_order'), 'entity_id')
                ->where('customer_email = ?', $email)->where('created_at >= ?', $row['requested_at'])->limit(1))
            || (bool)$db->fetchOne($db->select()->from($this->service->table(), 'quote_id')
                ->where('quote_id = ? OR email_key = ' . $db->quote($row['email_key']), (int)$row['quote_id'])
                ->where('status IN (?)', ['verify', 'pending', 'sending', 'submitted', 'unknown'])
                ->where('expires_at > ?', Repository::utc())->limit(1));
    }
}
