<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Economics;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Settings
{
    private const PATH = 'kramkit_cart_recovery/economics/';

    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function budgetCents(int $storeId): int
    {
        return self::cents($this->value('budget', $storeId));
    }

    public function marginBasisPoints(int $storeId): ?int
    {
        $value = $this->value('margin', $storeId);
        return preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', $value) && (float)$value <= 100
            ? self::cents($value)
            : null;
    }

    public function expiryHours(int $storeId): int
    {
        $value = filter_var($this->value('expiry_hours', $storeId), FILTER_VALIDATE_INT);
        return $value >= 1 && $value <= 168 ? $value : 0;
    }

    public function minimumImprovement(int $storeId): float
    {
        return self::cents($this->value('minimum_improvement', $storeId)) / 100;
    }

    public static function cents(mixed $amount): int
    {
        $decimal = (string)$amount;
        return preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $decimal) ? (int)round((float)$decimal * 100) : 0;
    }

    private function value(string $field, int $storeId): string
    {
        return trim((string)$this->config->getValue(self::PATH . $field, ScopeInterface::SCOPE_STORE, $storeId));
    }
}
