<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\GuestSeries;

use KramKit\AbandonedCartRecovery\Model\Campaign\{Repository, Signatures};
use KramKit\AbandonedCartRecovery\Model\Guest\Records as ServiceRecords;
use KramKit\AbandonedCartRecovery\Model\Storage;

class Records
{
    public const SERIES = 'kramkit_acr_guest_series';
    public const CONTACT = 'kramkit_acr_guest_contact';

    public function __construct(
        private readonly Storage $storage,
        private readonly Repository $campaign,
        private readonly ServiceRecords $service,
        private readonly Signatures $signatures
    ) {
    }

    public function table(string $name = self::SERIES): string
    {
        return $this->campaign->native($name);
    }

    public function row(int $id, bool $lock = false): ?array
    {
        $db = $this->storage->db();
        return $db->fetchRow($db->select()->from($this->table())->where('quote_id = ?', $id)->forUpdate($lock)) ?: null;
    }

    public function find(string $code, int $store, string $field): int
    {
        if (in_array($field, ['verify_key', 'grant_key'], true) && preg_match('/\A[0-9a-f]{64}\z/D', $code) && $store > 0) {
            $db = $this->storage->db();
            $id = $db->fetchOne($db->select()->from($this->table(), 'quote_id')
                ->where($field . ' = ?', hash('sha256', $code))->where('store_id = ?', $store));
            if ($id) {
                return (int)$id;
            }
        }
        throw new \DomainException();
    }

    /** For cart operations, lock the quote, service recipient, campaign recipient and series in that order. */
    public function locked(int $id, string $emailKey, string $recipient, callable $run): mixed
    {
        return $this->campaign->transaction(function () use ($id, $emailKey, $recipient, $run) {
            $db = $this->storage->db();
            $db->fetchOne($db->select()->from($this->table('quote'), 'entity_id')
                ->where('entity_id = ?', $id)->forUpdate(true));
            $blocked = $this->lockRecipient($emailKey, $recipient);
            return $run($this->storage->cart($id), $this->row($id, true), $blocked);
        });
    }

    public function lockRecipient(string $emailKey, string $recipient): bool
    {
        $this->service->lockRecipient($emailKey);
        return !empty($this->campaign->lockRecipient($recipient)['opted_out_at']);
    }

    public function update(int $id, array $data): void
    {
        $this->storage->db()->update($this->table(), $data, ['quote_id = ?' => $id]);
    }

    public function close(int $id, string $status): void
    {
        $this->update($id, [
            'status' => $status, 'verify_key' => null, 'grant_key' => null, 'address_cipher' => null, 'due_at' => null,
        ]);
    }

    public function returnCode(array $row): string
    {
        return $this->signatures->sign('guest-series-return', (string)$row['quote_id'], (string)$row['store_id'],
            $row['recipient_key'], $row['requested_at']);
    }
}
