<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Cron;

use KramKit\AbandonedCartRecovery\Model\Channel\Accounting;
use KramKit\AbandonedCartRecovery\Model\Channel\Registry;
use KramKit\AbandonedCartRecovery\Model\Channel\Worker;
use Psr\Log\LoggerInterface;

class Channels
{
    public function __construct(
        private readonly Registry $registry,
        private readonly Worker $worker,
        private readonly Accounting $accounting,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $now = time();
        $db = $this->registry->db();
        $jobs = $this->registry->table('job');
        $db->update($jobs, [
            'status' => 'unknown', 'reason' => 'worker_interrupted', 'payload' => null, 'accounting' => Accounting::terminal(),
            'updated_at' => gmdate('Y-m-d H:i:s', $now)
        ], ['status = ?' => 'sending', 'updated_at < ?' => gmdate('Y-m-d H:i:s', $now - 300)]);
        $db->update($jobs, [
            'status' => 'dead', 'reason' => 'expired', 'payload' => null, 'accounting' => Accounting::terminal(),
            'updated_at' => gmdate('Y-m-d H:i:s', $now)
        ], ['status = ?' => 'queued', 'expires_at <= ?' => $now]);
        foreach ($this->registry->due(30) as $id) {
            try {
                $this->worker->dispatch($id);
            } catch (\Throwable $error) {
                $this->logger->error('Cart recovery channel dispatch failed.', ['type' => $error::class]);
            }
        }
        $this->accounting->reconcile();
        $this->prune($now);
    }

    private function prune(int $now): void
    {
        $db = $this->registry->db();
        $jobs = $this->registry->table('job');
        $cutoff = gmdate('Y-m-d H:i:s', $now - 30 * 86400);
        $old = $db->fetchCol($db->select()->from($jobs, 'dispatch_id')
            ->where('updated_at < ?', $cutoff)->order('updated_at ASC')->limit(500));
        if ($old) {
            $db->delete($jobs, [
                'dispatch_id IN (?)' => $old, 'updated_at < ?' => $cutoff,
                'status NOT IN (?)' => ['queued', 'sending'], 'accounting NOT IN (?)' => ['accepted', 'terminal']
            ]);
        }
        $db->delete($this->registry->table('permission'), ['status = ?' => 'pending', 'expires_at <= ?' => $now]);
        $db->delete($this->registry->table('quota'), ['window_at > ?' => 0, 'window_at < ?' => $now - 2 * 86400]);
        $db->delete($this->registry->table('quota'), [
            'window_at = ?' => 0, 'until_at > ?' => 0, 'until_at < ?' => $now - 2 * 86400
        ]);
    }
}
