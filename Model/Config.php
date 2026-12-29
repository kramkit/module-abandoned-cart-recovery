<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    public const OFF = 0;
    public const PREVIEW = 1;
    public const LIVE = 2;
    private const PATH = 'kramkit_cart_recovery/general/';

    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    public function mode(int $storeId): int
    {
        $value = $this->get('mode', $storeId);
        return match ($value) {
            0, '0' => self::OFF,
            1, '1' => self::PREVIEW,
            2, '2' => self::LIVE,
            default => self::OFF,
        };
    }

    public function delayMinutes(int $storeId): int
    {
        return self::validDelay($this->get('delay_minutes', $storeId));
    }

    /**
     * Return zero for an invalid delay so callers can stop processing.
     */
    public static function validDelay(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]+$/D', (string)$value)) {
            return 0;
        }
        $delay = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 15, 'max_range' => 10080],
        ]);
        return $delay === false ? 0 : $delay;
    }

    /** The batch is shared across store views. Each worker has its own run budget. */
    public function batch(): int
    {
        $value = $this->scopeConfig->getValue(self::PATH . 'batch_size', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, '');
        return self::validBatch($value) ?: 100;
    }

    public static function validBatch(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,3}$/D', (string)$value)) {
            return 0;
        }
        return (int)$value <= 2000 ? (int)$value : 0;
    }

    public function guests(int $storeId): bool
    {
        return $storeId > 0 && $this->mode($storeId) !== self::OFF && $this->delayMinutes($storeId) > 0
            && (string)$this->scopeConfig->getValue('kramkit_cart_recovery/guest/enabled', ScopeInterface::SCOPE_STORE, $storeId) === '1';
    }

    public function identity(int $storeId): string
    {
        return $this->stringValue('identity', $storeId);
    }

    public function template(int $storeId): string
    {
        return $this->stringValue('template', $storeId);
    }

    private function stringValue(string $field, int $storeId): string
    {
        $value = $this->get($field, $storeId);
        return is_string($value) ? trim($value) : '';
    }

    private function get(string $field, int $storeId): mixed
    {
        return $this->scopeConfig->getValue(self::PATH . $field, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
