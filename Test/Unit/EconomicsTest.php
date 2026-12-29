<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Test\Unit;

use KramKit\AbandonedCartRecovery\Model\Economics\CartMargin;
use KramKit\AbandonedCartRecovery\Model\Economics\Revenue;
use KramKit\AbandonedCartRecovery\Model\Economics\Sample;
use KramKit\AbandonedCartRecovery\Model\Economics\Settings;
use PHPUnit\Framework\TestCase;

class EconomicsTest extends TestCase
{
    public function testMarginUsesMerchandiseCostAndTheFullFaceValue(): void
    {
        $margin = new CartMargin();
        $line = ['product_type' => 'simple', 'base_cost' => 50, 'quantity' => 2, 'base_row_total' => 200];
        self::assertTrue($margin->permits([$line], 2000, 4000));
        self::assertFalse($margin->permits([$line], 2000, 5000));
        self::assertFalse($margin->permits([['base_cost' => null] + $line], 2000, 0));
        self::assertFalse($margin->permits([['product_type' => 'bundle'] + $line], 2000, 0));
        self::assertFalse($margin->permits([], 2000, 0));
        self::assertSame(1290, Settings::cents('12.90'));
        self::assertSame(0, Settings::cents('1.999'));
    }

    public function testNetRevenueAccountsForDiscountCancellationAndRefunds(): void
    {
        $order = ['state' => 'processing', 'base_currency_code' => 'USD', 'order_currency_code' => 'EUR',
            'base_to_order_rate' => 0.8];
        $item = ['item_id' => 1, 'parent_item_id' => null, 'product_type' => 'simple', 'qty_ordered' => 4,
            'qty_canceled' => 1, 'row_total' => 400, 'discount_amount' => 40, 'discount_tax_compensation_amount' => 8,
            'base_cost' => 30];
        $refund = [1 => ['net' => 92.0, 'discount' => 10.0, 'quantity' => 1.0]];
        $revenue = new Revenue();
        self::assertSame(['revenue' => 184.0, 'discount' => 20.0, 'cost' => 48.0, 'retained_lines' => 1,
            'covered_lines' => 1], $revenue->order($order, [$item], $refund));
        $unpriced = $revenue->order($order, [['base_cost' => null] + $item], $refund);
        self::assertSame(0, $unpriced['covered_lines']);
        self::assertSame(0.0, $revenue->order(['state' => 'canceled'] + $order, [$item], $refund)['revenue']);
    }

    public function testSamplesRetainZeroOrderRecipientsAndMeasureUncertainty(): void
    {
        $treatment = new Sample();
        $control = new Sample();
        for ($number = 0; $number < 100; ++$number) {
            $treatment->add($number % 2 === 0 ? 0.0 : 20.0);
            $control->add($number % 2 === 0 ? 0.0 : 10.0);
        }
        $result = $treatment->compare($control, 5.0);
        self::assertSame('ready', $result['state']);
        self::assertEqualsWithDelta(5.0, $result['difference'], 0.001);
        self::assertTrue($result['lower'] < $result['difference'] && $result['upper'] > $result['difference']);
        self::assertSame('power', $treatment->compare($control, 1.0)['state']);
        self::assertSame('target', $treatment->compare($control, 0.0)['state']);
        self::assertSame('sample', $treatment->compare(new Sample(), 5.0)['state']);
        $control->add(null);
        self::assertSame('cost', $treatment->compare($control, 5.0)['state']);
    }
}
