<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Operations;

use KramKit\AbandonedCartRecovery\Model\Campaign\Signatures;
use KramKit\AbandonedCartRecovery\Model\Channel\Direct\Rejection;
use KramKit\AbandonedCartRecovery\Model\GuestSeries\Records as GuestSeriesRecords;
use KramKit\AbandonedCartRecovery\Model\Storage;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;

class Decisions
{
    private const SOURCES = [
        'account' => ['kramkit_cart_reminder', 'quote_id', 'requested_at', 'updated_at', 'due_at'],
        'guest' => ['kramkit_cart_guest', 'quote_id', 'requested_at', null, 'due_at'],
        'campaign' => ['kramkit_acr_enrollment', 'enrollment_id', 'enrolled_at', 'updated_at', 'due_at'],
        'guest_series' => [GuestSeriesRecords::SERIES, 'quote_id', 'requested_at', null, 'due_at'],
        'handoff' => ['kramkit_acr_delivery', 'delivery_key', 'claimed_at', 'updated_at', null],
        'relay' => ['kramkit_recovery_channel_job', 'dispatch_id', 'updated_at', 'updated_at', 'due_at']
    ];
    private const CHANNELS = ['email', 'sms', 'whatsapp', 'push'];
    public const REASONS = [
        ...Rejection::REASONS,
        'invalid_payload', 'invalid_relay', 'invalid_provider', 'subscription_expired', 'provider_rate_limit', 'provider_rejected', 'provider_failed',
        'provider_hard_bounce', 'provider_opt_out', 'provider_suppressed', 'provider_delivered',
        'ambiguous_transport', 'ambiguous_response', 'worker_interrupted', 'expired', 'campaign_wait',
        'quota_wait', 'opt_out', 'campaign_changed', 'eligibility_changed', 'permission_changed', 'provider_accepted'
    ];

    public function __construct(
        private readonly Storage $storage,
        private readonly ResourceConnection $resources,
        private readonly Signatures $signatures
    ) {
    }

    public function read(array $filter, int $limit, int $offset = 0): array
    {
        if ($filter['store'] === null || $filter['range'] === null || $offset >= Filters::ROW_LIMIT) {
            return [];
        }
        $source = $filter['source'];
        [$from, $until] = array_map(static fn (int $value): string => gmdate('Y-m-d H:i:s', $value), $filter['range']);
        $table = $this->source($source, $filter['store'])
            ->where('r.' . self::SOURCES[$source][2] . ' >= ?', $from)
            ->where('r.' . self::SOURCES[$source][2] . ' < ?', $until)
            ->order(['recorded_at DESC', 'record_id DESC'])
            ->limit(min($limit, Filters::ROW_LIMIT + 1 - $offset), $offset);
        if ($filter['status'] !== '') {
            $table->where('r.status = ?', $filter['status']);
        }
        $rows = $this->storage->db()->fetchAll($table);
        foreach ($rows as &$row) {
            // Use a display reference that cannot be submitted to any recovery action.
            $row['reference'] = substr($this->signatures->sign(
                'operations-decision', (string)$filter['store'], $source, (string)$row['record_id']
            ), 0, 16);
            unset($row['record_id']);
            $row['status'] = in_array($row['status'], Filters::STATUSES[$source], true) ? $row['status'] : 'other';
            $row['channel'] = in_array($row['channel'], self::CHANNELS, true) ? $row['channel'] : null;
            $row['reason'] = $row['reason'] === null || in_array($row['reason'], self::REASONS, true)
                ? $row['reason'] : 'other';
            if ($source === 'relay' && $row['due_at'] !== null) {
                $row['due_at'] = gmdate('Y-m-d H:i:s', (int)$row['due_at']);
            }
            if (!in_array($row['status'], ['queued', 'pending'], true)) {
                $row['due_at'] = null;
            }
        }
        unset($row);
        return $rows;
    }

    public function csv(array $filter): array
    {
        $rows = $this->read($filter, Filters::ROW_LIMIT + 1);
        $truncated = count($rows) > Filters::ROW_LIMIT;
        $stream = fopen('php://memory', 'w+b');
        try {
            fputcsv($stream, ['store_id', 'type', 'reference', 'status', 'reason', 'campaign_id', 'revision',
                'step', 'channel', 'recorded_at_utc', 'last_updated_at_utc', 'next_due_at_utc'], escape: '');
            foreach (array_slice($rows, 0, Filters::ROW_LIMIT) as $row) {
                // Only fixed codes, timestamps, generated references and numeric metadata enter the CSV.
                fputcsv($stream, [$filter['store'], $filter['source'], 'ref-' . $row['reference'], $row['status'],
                    $row['reason'], $row['campaign_id'], $row['revision'],
                    $row['step'] === null ? null : (int)$row['step'] + 1,
                    $row['channel'], $row['recorded_at'], $row['updated_at'], $row['due_at']], escape: '');
            }
            rewind($stream);
            return ['contents' => stream_get_contents($stream), 'truncated' => $truncated];
        } finally {
            fclose($stream);
        }
    }

    private function source(string $source, int $storeId): Select
    {
        [$table, $id, $recorded, $updated, $due] = self::SOURCES[$source];
        $null = new Expression('NULL');
        $columns = [
            'record_id' => $id,
            'recorded_at' => $recorded,
            'updated_at' => $updated ?? $null,
            'due_at' => $due ?? $null,
            'status',
            'reason' => $source === 'relay' ? 'reason' : $null,
            'campaign_id' => in_array($source, ['campaign', 'handoff'], true) ? 'campaign_id' : $null,
            'revision' => $source === 'campaign' ? 'revision' : $null,
            'step' => in_array($source, ['campaign', 'guest_series', 'handoff'], true) ? 'step' : $null,
            'channel' => match ($source) {
                'handoff', 'relay' => 'channel',
                'guest_series' => new Expression("'email'"),
                default => $null
            }
        ];
        if ($source === 'handoff') {
            unset($columns['revision']);
        }
        $query = $this->storage->db()->select()->from(['r' => $this->resources->getTableName($table)], $columns);
        if ($source === 'handoff') {
            $query
                ->joinInner(['e' => $this->resources->getTableName('kramkit_acr_enrollment')],
                    'e.enrollment_id = r.enrollment_id', ['revision'])
                ->where('e.store_id = ?', $storeId);
        } else {
            $query->where('r.store_id = ?', $storeId);
        }
        return $query;
    }
}
