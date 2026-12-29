<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Test\Unit;

use KramKit\AbandonedCartRecovery\Model\Catalog\Display;
use Magento\Catalog\Model\Product;
use Magento\Directory\Model\{Currency, CurrencyFactory};
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\{ScopeInterface, Store, StoreManagerInterface};
use PHPUnit\Framework\TestCase;

class CatalogTest extends TestCase
{
    public function testDisplayUsesTheSendingStoresLocaleAndCurrentCurrencyRate(): void
    {
        $display = $this->display(false);
        $name = 'Café 東京 ' . str_repeat('é', 105) . "\nExtra words for the title";
        $product = $this->fixture($name, 'simple', 16.0);
        $variant = $this->fixture('Cobalt finish', 'simple', 20.0);
        $items = $display->items([
            ['product' => $product, 'variant' => null, 'qty' => 1.25],
            ['product' => $this->fixture('Travel case', 'configurable', null), 'variant' => $variant, 'qty' => 2.0],
        ], 3);

        self::assertSame(mb_substr(str_replace("\n", ' ', $name), 0, 120, 'UTF-8'), $items[0]['name']);
        self::assertSame('1,25', $items[0]['qty']);
        self::assertStringContainsString('12,80', $items[0]['price']);
        self::assertStringContainsString('€', $items[0]['price']);
        self::assertSame('Travel case', $items[1]['name']);
        self::assertSame('Cobalt finish', $items[1]['variant']);
        self::assertStringContainsString('16,00', $items[1]['price']);
    }

    public function testOptionAndBundlePricesAreOmitted(): void
    {
        $option = $this->fixture('Monogram tag', 'simple', 15.0, true);
        $bundle = $this->fixture('Travel set', 'bundle', 25.0);
        $items = $this->display(false)->items([
            ['product' => $option, 'variant' => null, 'qty' => 1.0],
            ['product' => $bundle, 'variant' => null, 'qty' => 1.0],
        ], 3);

        self::assertSame(['', ''], array_column($items, 'price'));
    }

    public function testAdvertisedPriceRestrictionsHideAmounts(): void
    {
        $product = $this->fixture('Travel case', 'simple', 20.0);
        $items = $this->display(true)->items([['product' => $product, 'variant' => null, 'qty' => 1.0]], 3);

        self::assertSame(['name' => 'Travel case', 'variant' => '', 'qty' => '1', 'price' => ''], $items[0]);
    }

    private function display(bool $map): Display
    {
        $store = $this->createStub(Store::class);
        $store->method('getBaseCurrencyCode')->willReturn('USD');
        $store->method('getDefaultCurrencyCode')->willReturn('EUR');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturnMap([[3, $store]]);
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnMap([['general/locale/code', ScopeInterface::SCOPE_STORE, 3, 'fr_FR']]);
        $scope->method('isSetFlag')->willReturnMap([['sales/msrp/enabled', ScopeInterface::SCOPE_STORE, 3, $map]]);
        $currency = $this->createStub(Currency::class);
        $currency->method('load')->willReturnSelf();
        $currency->method('getRate')->willReturnMap([['EUR', 0.8]]);
        $currencies = $this->createStub(CurrencyFactory::class);
        $currencies->method('create')->willReturn($currency);
        return new Display($stores, $scope, $currencies);
    }

    private function fixture(string $name, string $type, ?float $price, bool $options = false): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getName')->willReturn($name);
        $product->method('getTypeId')->willReturn($type);
        $data = ['price' => $price, 'has_options' => $options, 'required_options' => $options];
        $product->method('getData')->willReturnCallback(static fn (string $key) => $data[$key] ?? null);
        return $product;
    }
}
