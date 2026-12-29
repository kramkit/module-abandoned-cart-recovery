<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Test\Unit;

use KramKit\AbandonedCartRecovery\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    public function testSharedWorkerLimits(): void
    {
        foreach (['1' => 1, 100 => 100, '2000' => 2000, 2001 => 0, -1 => 0, '0' => 0, '1.5' => 0] as $value => $expected) {
            self::assertSame($expected, Config::validBatch($value));
        }
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturn('invalid');
        self::assertSame(100, (new Config($scope))->batch());
    }

    public function testReadsExplicitStoreScope(): void
    {
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->expects(self::exactly(4))->method('getValue')->willReturnCallback(
            static function ($path, $type, $storeId) {
                self::assertSame(ScopeInterface::SCOPE_STORE, $type);
                self::assertSame(7, $storeId);
                return match ($path) {
                    'kramkit_cart_recovery/general/mode' => '2',
                    'kramkit_cart_recovery/general/delay_minutes' => '60',
                    'kramkit_cart_recovery/general/identity' => ' general ',
                    'kramkit_cart_recovery/general/template' => 'kramkit_cart_recovery_general_template',
                    default => throw new \LogicException('Unexpected config path'),
                };
            }
        );
        $config = new Config($scope);
        self::assertSame(Config::LIVE, $config->mode(7));
        self::assertSame(60, $config->delayMinutes(7));
        self::assertSame('general', $config->identity(7));
        self::assertSame('kramkit_cart_recovery_general_template', $config->template(7));
    }

    public function testInvalidValuesFailClosed(): void
    {
        foreach ([null, false, true, '', '2junk', '3', -1, 1.5, []] as $value) {
            $scope = $this->createStub(ScopeConfigInterface::class);
            $scope->method('getValue')->willReturn($value);
            self::assertSame(Config::OFF, (new Config($scope))->mode(3));
        }

        foreach ([null, false, true, '', '14', '10081', '60junk', '15.5', -1, []] as $value) {
            $scope = $this->createStub(ScopeConfigInterface::class);
            $scope->method('getValue')->willReturn($value);
            self::assertSame(0, (new Config($scope))->delayMinutes(3));
        }

        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturn(null);
        self::assertSame('', (new Config($scope))->identity(3));
        self::assertSame('', (new Config($scope))->template(3));
    }

    public function testValidModesAndDelayBounds(): void
    {
        foreach (['0' => Config::OFF, '1' => Config::PREVIEW, '2' => Config::LIVE] as $value => $mode) {
            $scope = $this->createStub(ScopeConfigInterface::class);
            $scope->method('getValue')->willReturn((string)$value);
            self::assertSame($mode, (new Config($scope))->mode(4));
        }
        self::assertSame(15, Config::validDelay('15'));
        self::assertSame(10080, Config::validDelay('10080'));
    }
}
