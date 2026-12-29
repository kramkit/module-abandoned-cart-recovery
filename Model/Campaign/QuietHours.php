<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class QuietHours
{
    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function next(int $now, int $storeId, array $settings): int
    {
        $value = $this->config->getValue('general/locale/timezone', ScopeInterface::SCOPE_STORE, $storeId);
        return self::nextAllowed(
            $now,
            new \DateTimeZone((string)$value),
            $settings['quiet_start'],
            $settings['quiet_end']
        );
    }

    public static function nextAllowed(int $now, \DateTimeZone $zone, string $start, string $end): int
    {
        if ($start === $end) {
            return $now;
        }
        $instant = new \DateTimeImmutable('@' . $now);
        $local = $instant->setTimezone($zone)->format('H:i');
        if (!self::blocked($local, $start, $end)) {
            return $now;
        }
        // Search real UTC minutes. A skipped or repeated local hour never becomes an invalid timestamp.
        $next = $now - ($now % 60) + 60;
        $limit = $now + 26 * 3600;
        while ($next <= $limit) {
            if (!self::blocked($instant->setTimestamp($next)->setTimezone($zone)->format('H:i'), $start, $end)) {
                return $next;
            }
            $next += 60;
        }
        throw new \RuntimeException('Unable to calculate the next local campaign window.');
    }

    private static function blocked(string $local, string $start, string $end): bool
    {
        return $start < $end ? $local >= $start && $local < $end : $local >= $start || $local < $end;
    }
}
