<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

use Magento\Framework\DB\Sql\Expression;

class Quota
{
    public function __construct(private readonly Registry $registry)
    {
    }

    /** Called with the account or job locked. */
    public function enrollment(int $customer, string $endpointKey, int $now): bool
    {
        $key = hash('sha256', 'enrollment:' . $customer);
        $destination = hash('sha256', 'enrollment-destination:' . $endpointKey);
        $window = $this->day($now);
        $bucket = $this->lock($key, $window);
        $recipientBucket = $this->lock($destination, $window);
        if ((int)$bucket['used'] >= 3 || (int)$recipientBucket['used'] >= 3) {
            return false;
        }
        $this->increment($key, $window, 0);
        $this->increment($destination, $window, 0);
        return true;
    }

    /** Returns the first eligible timestamp, or zero after reserving an attempt. */
    public function reserve(array $route, int $store, string $channel, int $now): int
    {
        $provider = $this->providerKey($route);
        $gate = $this->lock($provider, 0);
        if ((int)$gate['until_at'] > $now) {
            return (int)$gate['until_at'];
        }
        $dailyKey = hash('sha256', 'daily:' . $store . ':' . $channel);
        $day = $this->day($now);
        $daily = $this->lock($dailyKey, $day);
        if ((int)$daily['used'] >= $route['daily'] || (int)$daily['cost'] + $route['cost'] > $route['budget']) {
            return $day + 86400;
        }

        // The provider lock serializes the rolling minute across stores sharing a provider account or relay host.
        $db = $this->registry->db();
        $minute = $db->fetchRow($db->select()->from($this->registry->table('quota'), [
            'used' => new Expression('COALESCE(SUM(used), 0)'),
            'first_slot' => new Expression('MIN(window_at)')
        ])->where('bucket_key = ?', $provider)->where('window_at >= ?', $now - 59)->forUpdate(true));
        if ((int)$minute['used'] >= $route['rate']) {
            return max($now + 1, (int)$minute['first_slot'] + 60);
        }
        $this->lock($provider, $now);
        $this->increment($provider, $now, 0);
        $this->increment($dailyKey, $day, $route['cost']);
        return 0;
    }

    public function coolDown(array $route, int $until): void
    {
        $this->registry->db()->update(
            $this->registry->table('quota'),
            ['until_at' => new Expression('GREATEST(until_at, ' . $until . ')')],
            ['bucket_key = ?' => $this->providerKey($route), 'window_at = ?' => 0]
        );
    }

    private function providerKey(array $route): string
    {
        return hash('sha256', 'provider:' . $route['quota_key']);
    }

    private function day(int $now): int
    {
        return $now - $now % 86400;
    }

    private function lock(string $key, int $window): array
    {
        $db = $this->registry->db();
        $table = $this->registry->table('quota');
        $db->insertOnDuplicate($table, ['bucket_key' => $key, 'window_at' => $window], ['bucket_key']);
        return $db->fetchRow($db->select()->from($table)->where('bucket_key = ?', $key)
            ->where('window_at = ?', $window)->forUpdate(true));
    }

    private function increment(string $key, int $window, int $cost): void
    {
        $this->registry->db()->update(
            $this->registry->table('quota'),
            ['used' => new Expression('used + 1'), 'cost' => new Expression('cost + ' . $cost)],
            ['bucket_key = ?' => $key, 'window_at = ?' => $window]
        );
    }
}
