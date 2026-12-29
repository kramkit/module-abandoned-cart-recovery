<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Repository
{
    public function __construct(private readonly ResourceConnection $resources, private readonly Rules $rules)
    {
    }

    public function db(): AdapterInterface
    {
        $db = $this->resources->getConnection();
        if ($db !== $this->resources->getConnection('checkout') || $db !== $this->resources->getConnection('sales')) {
            throw new \RuntimeException('Cart campaigns require a shared checkout, sales and customer database.');
        }
        return $db;
    }

    public function table(string $name): string
    {
        return $this->resources->getTableName('kramkit_acr_' . $name);
    }

    public function native(string $name): string
    {
        return $this->resources->getTableName($name);
    }

    public function get(int $campaignId, bool $lock = false): ?array
    {
        $row = $this->row('campaign', 'campaign_id', $campaignId, $lock);
        return $row ? $this->decode($row) : null;
    }

    public function forStore(int $storeId): array
    {
        $db = $this->db();
        return array_map($this->decode(...), $db->fetchAll($db->select()
            ->from($this->table('campaign'))->where('store_id = ?', $storeId)->order('campaign_id DESC')));
    }

    /** Rotate between published campaigns, including when one store has more carts than a cron batch. */
    public function published(int $limit): array
    {
        $db = $this->db();
        return array_map($this->decode(...), $db->fetchAll($db->select()
            ->from($this->table('campaign'))->where('state = ?', 'published')
            ->order(['scanned_at ASC', 'campaign_id ASC'])->limit($limit)));
    }

    public function scan(int $campaignId, int $revision, int $previous, int $cursor): void
    {
        $this->db()->update($this->table('campaign'), [
            'scan_after' => $cursor, 'scanned_at' => self::utc(),
        ], ['campaign_id = ?' => $campaignId, 'revision = ?' => $revision, 'scan_after = ?' => $previous]);
    }

    public function hasCampaign(int $storeId): bool
    {
        $db = $this->db();
        return (bool)$db->fetchOne($db->select()->from($this->table('campaign'), 'campaign_id')
            ->where('store_id = ?', $storeId)->limit(1));
    }

    public function save(int $storeId, int $campaignId, int $revision, string $name, array $draft): int
    {
        $name = trim($name);
        if ($name === '' || !preg_match('/^.{1,120}$/usD', $name) || preg_match('/[\r\n\x00]/', $name)) {
            throw new \DomainException('Enter a campaign name between 1 and 120 characters.');
        }
        $draft = $this->rules->validate($draft);
        return $this->transaction(function () use ($storeId, $campaignId, $revision, $name, $draft): int {
            $db = $this->db();
            $data = [
                'name' => $name,
                'draft' => json_encode($draft, JSON_THROW_ON_ERROR),
                'state' => 'draft',
                'audience_summary' => null,
                'seed_at' => null,
                'scan_after' => 0,
                'scanned_at' => null,
                'revision' => $revision + 1,
            ];
            if (!$campaignId) {
                if ($revision !== 0) {
                    throw new \DomainException('Reload the campaign and try again.');
                }
                $db->insert($this->table('campaign'), $data + ['store_id' => $storeId]);
                return (int)$db->lastInsertId($this->table('campaign'));
            }
            $current = $this->assertRevision($storeId, $campaignId, $revision);
            if ($current['draft'] !== $draft || $current['name'] !== $name) {
                $db->update($this->table('campaign'), $data, ['campaign_id = ?' => $campaignId]);
            }
            return $campaignId;
        });
    }

    public function stamp(int $storeId, int $campaignId, int $revision, array $data): void
    {
        $this->transaction(function () use ($storeId, $campaignId, $revision, $data): void {
            $campaign = $this->assertRevision($storeId, $campaignId, $revision);
            if ($campaign['state'] === 'published') {
                throw new \DomainException('Pause the campaign before reviewing this revision.');
            }
            $this->db()->update($this->table('campaign'), $data, ['campaign_id = ?' => $campaignId]);
        });
    }

    public function publish(int $storeId, int $campaignId, int $revision, string $previewKey): void
    {
        $this->transaction(function () use ($storeId, $campaignId, $revision, $previewKey): void {
            $campaign = $this->assertRevision($storeId, $campaignId, $revision);
            if ($campaign['state'] === 'published' || !$campaign['seed_at']
                || strtotime($campaign['seed_at'] . ' UTC') < time() - 86400
                || !$campaign['audience_summary'] || !hash_equals($campaign['audience_summary']['key'], $previewKey)
                || $campaign['audience_summary']['at'] < time() - 3600
            ) {
                throw new \DomainException('Review a current audience comparison and complete an inbox test before publishing.');
            }
            $this->db()->update($this->table('campaign'), [
                'state' => 'published',
                'published' => json_encode($campaign['draft'], JSON_THROW_ON_ERROR),
                'started_at' => self::utc(),
                'recipient_cap' => $campaign['draft']['frequency_limit'],
                'scan_after' => 0,
                'scanned_at' => null,
            ], ['campaign_id = ?' => $campaignId]);
        });
    }

    public function pause(int $storeId, int $campaignId, int $revision): void
    {
        $this->transaction(function () use ($storeId, $campaignId, $revision): void {
            $campaign = $this->assertRevision($storeId, $campaignId, $revision);
            if ($campaign['state'] !== 'published') {
                throw new \DomainException('Only published campaigns can be paused.');
            }
            $this->db()->update($this->table('campaign'), [
                'state' => 'paused', 'revision' => $revision + 1, 'audience_summary' => null, 'seed_at' => null,
            ], ['campaign_id = ?' => $campaignId]);
        });
    }

    public function assertRevision(int $storeId, int $campaignId, int $revision): array
    {
        $current = $this->get($campaignId, true);
        if (!$current || (int)$current['store_id'] !== $storeId || (int)$current['revision'] !== $revision) {
            throw new \DomainException('Reload the campaign in the selected store view.');
        }
        return $current;
    }

    public function row(string $table, string $column, int|string $value, bool $lock = false): ?array
    {
        $db = $this->db();
        $row = $db->fetchRow($db->select()->from($this->table($table))->where($column . ' = ?', $value)
            ->forUpdate($lock));
        return $row ?: null;
    }

    public function lockRecipient(string $key): ?array
    {
        $db = $this->db();
        $db->insertOnDuplicate($this->table('recipient'), ['recipient_key' => $key], ['recipient_key']);
        return $this->row('recipient', 'recipient_key', $key, true);
    }

    public function transaction(callable $operation): mixed
    {
        $db = $this->db();
        if ($db->getTransactionLevel() !== 0) {
            throw new \LogicException('Campaign changes require an independent transaction.');
        }
        $db->beginTransaction();
        try {
            $result = $operation();
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public static function utc(?int $instant = null): string
    {
        return gmdate('Y-m-d H:i:s', $instant ?? time());
    }

    private function decode(array $row): array
    {
        foreach (['draft', 'published', 'audience_summary'] as $field) {
            $row[$field] = $row[$field] === null ? null : json_decode($row[$field], true, flags: JSON_THROW_ON_ERROR);
        }
        return $row;
    }
}
