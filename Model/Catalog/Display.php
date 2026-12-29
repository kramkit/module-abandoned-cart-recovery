<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Catalog;

use Magento\Catalog\Model\Product;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use NumberFormatter;

class Display
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $scope,
        private readonly CurrencyFactory $currencies
    ) {
    }

    public function items(array $lines, int $storeId): array
    {
        $store = $this->stores->getStore($storeId);
        $locale = (string)$this->scope->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $storeId) ?: 'en_US';
        $decimal = new NumberFormatter($locale, NumberFormatter::DECIMAL);
        $decimal->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 4);
        $money = new NumberFormatter($locale, NumberFormatter::CURRENCY);
        $base = (string)$store->getBaseCurrencyCode();
        $currency = (string)$store->getDefaultCurrencyCode();
        $rate = $this->rate($storeId, $base, $currency);

        $items = [];
        foreach ($lines as $line) {
            $product = $line['product'];
            $variant = $line['variant'];
            $name = $this->title($product);
            $variantName = $variant ? $this->title($variant) : '';
            $priced = $variant ?? $product;
            $price = $priced->getData('price');
            $amount = '';
            if ($rate !== null && $product->getTypeId() !== 'bundle' && !$priced->getData('has_options')
                && !$priced->getData('required_options') && is_numeric($price) && $price >= 0
                && is_finite((float)$price * $rate)
            ) {
                $amount = (string)$money->formatCurrency((float)$price * $rate, $currency);
            }
            $items[] = ['name' => $name, 'variant' => $name === $variantName ? '' : $variantName,
                'qty' => (string)$decimal->format($line['qty']), 'price' => $amount];
        }
        return $items;
    }

    private function rate(int $storeId, string $base, string $currency): ?float
    {
        if ($this->scope->isSetFlag('sales/msrp/enabled', ScopeInterface::SCOPE_STORE, $storeId)
            || !preg_match('/^[A-Z]{3}$/D', $base) || !preg_match('/^[A-Z]{3}$/D', $currency)
        ) {
            return null;
        }
        try {
            $rate = $base === $currency ? 1.0 : (float)$this->currencies->create()->load($base)->getRate($currency);
        } catch (LocalizedException) {
            return null;
        }
        return $rate > 0 && is_finite($rate) ? $rate : null;
    }

    public function title(Product $product): string
    {
        $value = preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]+/u', ' ', (string)$product->getName()) ?? '';
        return mb_substr(trim($value), 0, 120, 'UTF-8');
    }
}
