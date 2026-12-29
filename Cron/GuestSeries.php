<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Cron;

use KramKit\AbandonedCartRecovery\Model\Campaign\Repository;
use KramKit\AbandonedCartRecovery\Model\Config;
use KramKit\AbandonedCartRecovery\Model\Guest\Records as ServiceRecords;
use KramKit\AbandonedCartRecovery\Model\GuestSeries\{Processor, Records, Settings};
use KramKit\AbandonedCartRecovery\Model\Storage;
use Psr\Log\LoggerInterface;

class GuestSeries
{
    public function __construct(
        private readonly Records $records,
        private readonly ServiceRecords $service,
        private readonly Repository $campaign,
        private readonly Storage $storage,
        private readonly Settings $settings,
        private readonly Processor $processor,
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $start = hrtime(true);
        $db = $this->storage->db();
        $series = $this->records->table();
        $now = time();
        $stores = $db->fetchCol($db->select()->distinct()->from($series, 'store_id')->where('address_cipher IS NOT NULL'));
        foreach ($stores as $store) {
            $settings = $this->settings->get((int)$store);
            $ids = $db->fetchCol($db->select()->from($series, 'quote_id')
                ->where('store_id = ?', $store)->where('address_cipher IS NOT NULL')
                ->where('policy_key <> ?', $settings['key'] ?? '')->limit(100));
            foreach ($ids as $id) {
                $this->close((int)$id, 'closed', static fn (array $row): bool => $row['policy_key'] !== ($settings['key'] ?? ''));
            }
        }
        $blocked = $db->fetchCol($db->select()->from(['s' => $series], 'quote_id')
            ->joinLeft(['m' => $this->campaign->table('recipient')], 's.recipient_key = m.recipient_key', [])
            ->joinLeft(['g' => $this->service->table('guest_block')], 's.email_key = g.email_key', [])
            ->where('s.address_cipher IS NOT NULL')->where('m.opted_out_at IS NOT NULL OR g.email_key IS NOT NULL')->limit(100));
        foreach ($blocked as $id) {
            $this->close((int)$id, 'withdrawn',
                fn (array $row, bool $optOut): bool => $optOut || $this->service->blocked($row['email_key'], true));
        }
        $sending = $db->fetchCol($db->select()->from($series, 'quote_id')
            ->where('status = ?', 'sending')->where('due_at <= ?', Repository::utc($now - 1800))->limit(100));
        foreach ($sending as $id) {
            $this->close((int)$id, 'unknown', static fn (array $row): bool =>
                $row['status'] === 'sending' && $row['due_at'] <= Repository::utc($now - 1800));
        }
        $until = Repository::utc($now);
        $expired = $db->fetchCol($db->select()->from($series, 'quote_id')->where('expires_at <= ?', $until)
            ->order('expires_at')->limit(500));
        if ($expired) {
            $db->delete($series, ['quote_id IN (?)' => $expired, 'expires_at <= ?' => $until]);
        }
        $contacts = $this->records->table(Records::CONTACT);
        $cutoff = Repository::utc($now - 10 * 86400);
        $old = $db->fetchCol($db->select()->distinct()->from($contacts, 'quote_id')
            ->where('claimed_at <= ?', $cutoff)->limit(500));
        if ($old) {
            $db->delete($contacts, ['quote_id IN (?)' => $old, 'claimed_at <= ?' => $cutoff]);
        }
        $due = $db->fetchCol($db->select()->from($series, 'quote_id')
            ->where('status = ?', 'pending')->where('due_at <= ?', $until)
            ->order(['due_at ASC', 'quote_id ASC'])->limit($this->config->batch()));
        foreach ($due as $id) {
            if (hrtime(true) - $start >= 30_000_000_000) {
                break;
            }
            try {
                $this->processor->deliver((int)$id);
            } catch (\Throwable $error) {
                $this->logger->error('Guest cart marketing check failed.', ['type' => $error::class]);
            }
        }
    }

    private function close(int $id, string $status, callable $match): void
    {
        try {
            $row = $this->records->row($id);
            if ($row) {
                $this->records->locked($id, $row['email_key'], $row['recipient_key'],
                    function (?array $cart, ?array $current, bool $blocked) use ($id, $row, $status, $match): void {
                        if ($current && $current['recipient_key'] === $row['recipient_key'] && $match($current, $blocked)) {
                            $this->records->close($id, $status);
                        }
                    });
            }
        } catch (\Throwable $error) {
            $this->logger->error('Guest cart marketing cleanup failed.', ['type' => $error::class]);
        }
    }
}
