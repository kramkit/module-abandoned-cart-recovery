<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Cron;

use KramKit\AbandonedCartRecovery\Model\Policy;
use KramKit\AbandonedCartRecovery\Model\Processor;
use KramKit\AbandonedCartRecovery\Model\Storage;
use Psr\Log\LoggerInterface;

class Process
{
    public function __construct(
        private readonly Storage $storage,
        private readonly Processor $processor,
        private readonly LoggerInterface $logger,
        private readonly \KramKit\AbandonedCartRecovery\Model\Config $config
    ) {
    }

    public function execute(): void
    {
        $start = hrtime(true);
        $limit = $this->config->batch();
        $db = $this->storage->db();
        $table = $this->storage->table();
        $due = $db->select()->from($table, 'quote_id')->where('status = ?', 'pending')
            ->where('due_at <= ?', gmdate('Y-m-d H:i:s'))->order(['due_at ASC', 'quote_id ASC'])->limit($limit);
        foreach ($db->fetchCol($due) as $id) {
            if (hrtime(true) - $start >= 30_000_000_000) {
                break;
            }
            try {
                $this->processor->process((int)$id);
            } catch (\Throwable $error) {
                $this->logger->error('Cart reminder check failed.', ['type' => $error::class]);
            }
        }
        // A worker may have stopped after transport acceptance but before writing the result.
        $deadline = gmdate('Y-m-d H:i:s', time() - 1800);
        $stale = $db->fetchCol($db->select()->from($table, 'quote_id')->where('status = ?', 'sending')
            ->where('updated_at < ?', $deadline)->limit(100));
        if ($stale) {
            $db->update($table, ['status' => 'unknown', 'updated_at' => gmdate('Y-m-d H:i:s')], [
                'quote_id IN (?)' => $stale, 'status = ?' => 'sending', 'updated_at < ?' => $deadline
            ]);
        }
        $cutoff = gmdate('Y-m-d H:i:s', time() - Policy::RETENTION);
        $old = $db->fetchCol($db->select()->from($table, 'quote_id')
            ->where('requested_at < ?', $cutoff)->order('requested_at ASC')->limit(500));
        if ($old) {
            $db->delete($table, ['quote_id IN (?)' => $old, 'requested_at < ?' => $cutoff]);
        }
    }
}
