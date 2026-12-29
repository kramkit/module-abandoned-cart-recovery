<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Operations;

use KramKit\AbandonedCartRecovery\Model\Campaign\Repository;
use KramKit\AbandonedCartRecovery\Model\Campaign\Signatures;
use KramKit\AbandonedCartRecovery\Model\Channel\Gateway;
use KramKit\AbandonedCartRecovery\Model\Channel\Registry;
use KramKit\AbandonedCartRecovery\Model\Guest\Records;

class Suppressions
{
    public const BLOCKS = ['hard_bounce', 'service_opt_out', 'marketing_opt_out'];

    public function __construct(
        private readonly Gateway $gateway,
        private readonly Registry $registry,
        private readonly Repository $campaigns,
        private readonly Signatures $signatures,
        private readonly Records $guests
    ) {
    }

    public function lookup(string $email): array
    {
        $email = $this->normalize($email);
        return [
            'service' => $this->registry->blocked([$this->registry->endpointKey('service_email', $email)]),
            'guest_request' => $this->guests->blocked($this->guests->emailKey($email)),
            'marketing_email' => $this->registry->blocked([$this->registry->endpointKey('email', $email)]),
            'campaign_opt_out' => !empty(
                $this->campaigns->row('recipient', 'recipient_key', $this->signatures->recipient($email))['opted_out_at']
            )
        ];
    }

    public function block(string $email, string $reason): void
    {
        $email = $this->normalize($email);
        if (!in_array($reason, self::BLOCKS, true)) {
            throw new \InvalidArgumentException('Invalid email suppression reason.');
        }
        $this->campaigns->transaction(function () use ($email, $reason): void {
            match ($reason) {
                'hard_bounce' => $this->gateway->blockEmail($email, 'hard_bounce'),
                'service_opt_out' => $this->registry->block($this->registry->endpointKey('service_email', $email), 'opt_out'),
                'marketing_opt_out' => $this->stopMarketing($email)
            };
        });
    }

    private function stopMarketing(string $email): void
    {
        $key = $this->signatures->recipient($email);
        $recipient = $this->campaigns->lockRecipient($key);
        $db = $this->campaigns->db();
        if (empty($recipient['opted_out_at'])) {
            $db->update($this->campaigns->table('recipient'), ['opted_out_at' => Repository::utc()], [
                'recipient_key = ?' => $key
            ]);
        }
        $this->gateway->blockEmail($email, 'opt_out');
        $accounts = $db->fetchAll($db->select()->from($this->campaigns->native('customer_entity'), ['entity_id', 'email'])
            ->where('email = ?', $email)->order('entity_id ASC'));
        foreach ($accounts as $account) {
            if (strtolower(trim($account['email'])) === $email) {
                $this->gateway->suppress((int)$account['entity_id']);
            }
        }
    }

    private function normalize(string $email): string
    {
        $email = strtolower(trim($email));
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Invalid email address.');
        }
        return $email;
    }
}
