<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Operations;

use KramKit\AbandonedCartRecovery\Model\GuestSeries\Records as GuestSeriesRecords;
use KramKit\AbandonedCartRecovery\Model\Storage;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;

use Magento\Framework\DB\Sql\Expression;

class QueueHealth
{
    private const QUEUES = [
        'account' => ['kramkit_cart_reminder', 'pending', 'updated_at'],
        'guest' => ['kramkit_cart_guest', 'pending', 'due_at'],
        'campaign' => ['kramkit_acr_enrollment', 'pending', 'updated_at'],
        'guest_series' => [GuestSeriesRecords::SERIES, 'pending', 'due_at'],
        'relay' => ['kramkit_recovery_channel_job', 'queued', 'updated_at']
    ];
    public const JOBS = [
        'account' => 'kramkit_cart_recovery_process',
        'guest' => 'kramkit_cart_recovery_guests',
        'campaign' => 'kramkit_acr_campaign_process',
        'guest_series' => 'kramkit_acr_guest_series',
        'relay' => 'kramkit_cart_recovery_channels'
    ];
    public const STALE_MINUTES = 5;

    public function __construct(
        private readonly Storage $storage,
        private readonly ResourceConnection $resources
    ) {
    }

    public function queues(int $storeId, int $now): array
    {
        $result = [];
        $db = $this->storage->db();
        foreach (self::QUEUES as $type => [$table, $waiting, $claimTime]) {
            $unix = $type === 'relay';
            $queued = 'status = ' . $db->quote($waiting);
            $due = $queued . ' AND due_at <= ' . $db->quote($unix ? $now : gmdate('Y-m-d H:i:s', $now));
            $row = $db->fetchRow($db->select()->from($this->resources->getTableName($table), [
                'queued' => new Expression('COUNT(CASE WHEN ' . $queued . ' THEN 1 END)'),
                'due' => new Expression('COUNT(CASE WHEN ' . $due . ' THEN 1 END)'),
                'oldest_due' => new Expression('MIN(CASE WHEN ' . $due . ' THEN due_at END)'),
                'in_flight' => new Expression("COUNT(CASE WHEN status = 'sending' THEN 1 END)"),
                'oldest_in_flight' => new Expression("MIN(CASE WHEN status = 'sending' THEN $claimTime END)")
            ])->where('store_id = ?', $storeId)->where('status IN (?)', [$waiting, 'sending']));
            if ($unix && $row['oldest_due'] !== null) {
                $row['oldest_due'] = gmdate('Y-m-d H:i:s', (int)$row['oldest_due']);
            }
            $row['oldest_due_seconds'] = $row['oldest_due'] === null ? null
                : max(0, $now - strtotime($row['oldest_due'] . ' UTC'));
            $result[$type] = $row;
        }
        return $result;
    }

    public function cron(int $now): array
    {
        $result = [];
        $db = $this->storage->db();
        $time = gmdate('Y-m-d H:i:s', $now);
        $stale = gmdate('Y-m-d H:i:s', $now - self::STALE_MINUTES * 60);
        foreach (self::JOBS as $type => $code) {
            $schedule = $db->select()->from($this->resources->getTableName('cron_schedule'), [
                'status', 'scheduled_at', 'executed_at', 'finished_at'
            ])->where('job_code = ?', $code)->where('scheduled_at <= ?', $time)
                ->where('scheduled_at >= ?', gmdate('Y-m-d H:i:s', $now - 86400));
            $latest = $db->fetchRow((clone $schedule)->where('status IN (?)', ['success', 'error', 'missed'])
                ->order(['scheduled_at DESC', 'schedule_id DESC'])->limit(1));
            $lastSuccess = $db->fetchOne((clone $schedule)->reset(Select::COLUMNS)->columns('finished_at')
                ->where('status = ?', 'success')->order(['scheduled_at DESC', 'schedule_id DESC'])->limit(1));
            $stalled = $db->fetchRow((clone $schedule)->where('status = ?', 'running')
                ->where('COALESCE(executed_at, scheduled_at) <= ?', $stale)->limit(1));

            if ($stalled) {
                $health = 'stalled';
            } elseif ($latest && in_array($latest['status'], ['error', 'missed'], true)) {
                $health = 'attention';
            } elseif ($lastSuccess && $lastSuccess >= $stale) {
                $health = 'recent';
            } else {
                $health = $latest ? 'stale' : 'no_history';
            }
            $result[$type] = ['health' => $health, 'last_success' => $lastSuccess ?: null,
                'last_status' => $latest['status'] ?? null, 'last_scheduled' => $latest['scheduled_at'] ?? null];
        }
        return $result;
    }
}
