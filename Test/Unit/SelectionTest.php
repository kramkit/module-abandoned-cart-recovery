<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Test\Unit;

use KramKit\AbandonedCartRecovery\Model\Guest\Selection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SelectionTest extends TestCase
{
    public function testOnlyCatalogueSelectionsSurvive(): void
    {
        $item = $this->item([
            'product' => 999,
            'qty' => 50,
            'options' => [11 => '21', 12 => ['31', 32], 13 => '', 14 => [], 15 => null],
            'super_attribute' => [40 => 41],
            'bundle_option' => [50 => 51],
            'links' => [61],
            'custom_price' => 0.01,
            'related_product' => '777',
            'form_key' => 'original-session',
            'customer_email' => 'test@example.invalid',
            'coupon_code' => 'TESTCODE',
        ]);

        self::assertSame([
            'qty' => 2.5,
            'product' => 42,
            'options' => [11 => 21, 12 => [31, 32]],
        ], (new Selection())->read($item, [11 => [21, 22], 12 => [31, 32, 33]]));
    }

    public function testNormalizesNativeProductTypeSelections(): void
    {
        $selection = new Selection();
        $base = ['qty' => 2.5, 'product' => 42];
        self::assertSame($base + ['super_attribute' => [15 => 72]], $selection->read($this->item([
            'super_attribute' => [15 => '72', 16 => ''],
        ], 'configurable'), []));
        self::assertSame($base + [
            'bundle_option' => [16 => 73, 17 => [74, 75]],
            'bundle_option_qty' => [16 => 3.0, 17 => 1.5],
        ], $selection->read($this->item([
            'bundle_option' => [16 => '73', 17 => ['74', 75], 18 => []],
            'bundle_option_qty' => [16 => '3', 17 => 1.5],
        ], 'bundle'), []));
        self::assertSame($base + ['links' => [52, 53]], $selection->read(
            $this->item(['links' => ['52', 53]], 'downloadable'),
            []
        ));
        self::assertSame($base, $selection->read($this->item([], 'virtual'), []));
    }

    #[DataProvider('unsafeSelections')]
    public function testRejectsUnsafeSelections(string $type, array $data): void
    {
        $this->expectException(\DomainException::class);
        (new Selection())->read($this->item($data, $type), [11 => [21, 22]]);
    }

    public static function unsafeSelections(): iterable
    {
        yield 'personal engraving' => ['simple', ['options' => [12 => 'Sample engraving']]];
        yield 'numeric text for a field' => ['simple', ['options' => [12 => '21']]];
        yield 'file upload metadata' => ['simple', ['options' => [12 => ['title' => 'private.txt', 'size' => 20]]]];
        yield 'date fields' => ['simple', ['options' => [12 => ['month' => 3, 'day' => 15, 'year' => 2026]]]];
        yield 'removed choice' => ['simple', ['options' => [11 => '23']]];
        yield 'mixed valid and removed choices' => ['simple', ['options' => [11 => [21, 23]]]];
        yield 'invalid option ID' => ['simple', ['options' => ['011' => 21]]];
        yield 'fractional choice ID' => ['simple', ['options' => [11 => 21.5]]];
        yield 'nested selection' => ['simple', ['options' => [11 => [[21]]]]];
        yield 'option list must be an array' => ['simple', ['options' => '21']];
        yield 'missing variant' => ['configurable', []];
        yield 'blank variant' => ['configurable', ['super_attribute' => [15 => '']]];
        yield 'array for single variant' => ['configurable', ['super_attribute' => [15 => [72]]]];
        yield 'missing bundle choices' => ['bundle', []];
        yield 'invalid bundle choice' => ['bundle', ['bundle_option' => [16 => [0]]]];
        yield 'negative bundle quantity' => ['bundle', ['bundle_option' => [16 => 73], 'bundle_option_qty' => [16 => -1]]];
        yield 'excessive bundle quantity' => ['bundle', ['bundle_option' => [16 => 73], 'bundle_option_qty' => [16 => 100001]]];
        yield 'non-numeric bundle quantity' => ['bundle', ['bundle_option' => [16 => 73], 'bundle_option_qty' => [16 => 'one']]];
        yield 'invalid link' => ['downloadable', ['links' => [52, '53x']]];
        yield 'unsupported product type' => ['grouped', []];
    }

    #[DataProvider('invalidQuantities')]
    public function testRejectsInvalidStoredQuantity(float $qty): void
    {
        $this->expectException(\DomainException::class);
        (new Selection())->read(['qty' => $qty] + $this->item([]), []);
    }

    public static function invalidQuantities(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-1.0];
        yield 'above maximum' => [100000.1];
        yield 'infinite' => [INF];
        yield 'not a number' => [NAN];
    }

    public function testRejectsMalformedSelectionJson(): void
    {
        $this->expectException(\JsonException::class);
        (new Selection())->read(['selection' => '{'] + $this->item([]), []);
    }

    private function item(array $selection, string $type = 'simple'): array
    {
        return [
            'selection' => json_encode($selection, JSON_THROW_ON_ERROR),
            'product_type' => $type,
            'product_id' => '42',
            'qty' => '2.5000',
        ];
    }
}
