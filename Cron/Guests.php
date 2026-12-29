<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Cron;

use KramKit\AbandonedCartRecovery\Model\Guest\{Records, Workflow};
use KramKit\AbandonedCartRecovery\Model\Storage;
use Psr\Log\LoggerInterface;

class Guests
{
    public function __construct(
        private readonly Records $records,
        private readonly Storage $storage,
        private readonly Workflow $workflow,
        private readonly LoggerInterface $logger,
        private readonly \KramKit\AbandonedCartRecovery\Model\Config $config
    ) {
    }

    public function execute(): void
    {
        $start = hrtime(true);
        $limit = $this->config->batch();
        $db = $this->storage->db();
        $now = gmdate('Y-m-d H:i:s');
        $ids = $db->fetchCol($db->select()->from($this->records->table(), 'quote_id')
            ->where('status = ?', 'pending')->where('due_at <= ?', $now)->order('due_at')->limit($limit));
        foreach ($ids as $id) {
            if (hrtime(true) - $start >= 30_000_000_000) {
                break;
            }
            try {
                $this->workflow->deliver((int)$id);
            } catch (\Throwable $e) {
                $this->logger->error('Guest reminder check failed.', ['type' => $e::class]);
            }
        }
        $deadline = gmdate('Y-m-d H:i:s', time() - 1800);
        $stale = $db->fetchCol($db->select()->from($this->records->table(), 'quote_id')->where('status = ?', 'sending')
            ->where('due_at < ?', $deadline)->limit(100));
        if ($stale) {
            $db->update($this->records->table(), ['status' => 'unknown'], [
                'quote_id IN (?)' => $stale, 'status = ?' => 'sending', 'due_at < ?' => $deadline
            ]);
        }
        foreach (['guest' => 'quote_id', 'limit' => 'bucket'] as $suffix => $key) {
            $table = $this->records->table($suffix);
            $keys = $db->fetchCol($db->select()->from($table, $key)->where('expires_at <= ?', $now)
                ->order('expires_at')->limit(500));
            if ($keys) {
                $db->delete($table, [$key . ' IN (?)' => $keys, 'expires_at <= ?' => $now]);
            }
        }
    }
}
