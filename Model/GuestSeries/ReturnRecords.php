<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\GuestSeries;

use KramKit\AbandonedCartRecovery\Model\{Binding, Config, Storage};
use KramKit\AbandonedCartRecovery\Model\Guest\Records as ServiceRecords;
use Magento\Framework\App\ResourceConnection;

/** Adapt guest marketing grants to the existing selection, review and restore workflow. */
class ReturnRecords extends ServiceRecords
{
    public function __construct(
        ResourceConnection $resources,
        Storage $storage,
        Binding $binding,
        Config $config,
        private readonly Records $series,
        private readonly Eligibility $eligible
    ) {
        parent::__construct($resources, $storage, $binding, $config);
    }

    public function row(int $id, bool $lock = false): ?array
    {
        if ($lock) {
            $old = $this->series->row($id);
            if (!$old || $this->series->lockRecipient($old['email_key'], $old['recipient_key'])
                || $this->blocked($old['email_key'], true)
            ) {
                return null;
            }
        }
        $row = $this->series->row($id, $lock);
        if (!$row || !$row['grant_key'] || !in_array($row['status'], ['pending', 'sending', 'complete'], true)
            || ($lock && ($row['recipient_key'] !== $old['recipient_key'] || $row['requested_at'] !== $old['requested_at']))
        ) {
            return null;
        }
        $row['status'] = 'submitted';
        return $row;
    }

    public function find(string $code, int $store, bool $stop = false): int
    {
        if ($stop) {
            throw new \DomainException();
        }
        return $this->series->find($code, $store, 'grant_key');
    }

    public function current(?array $cart, array $row, bool $return = false): bool
    {
        $email = $this->eligible->address($row);
        return $return && $email && $this->eligible->current($cart, $row, $email);
    }

    public function update(int $id, array $data): void
    {
        $this->series->close($id, $data['status']);
    }
}
