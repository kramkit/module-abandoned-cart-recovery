<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Test\Unit;

use KramKit\AbandonedCartRecovery\Model\Campaign\{QuietHours, Rules, Signatures};
use Magento\Framework\App\DeploymentConfig;
use PHPUnit\Framework\TestCase;

class CampaignTest extends TestCase
{
    public function testTemplateAssignmentsAreStableAndSeparateFromRelaySteps(): void
    {
        $rules = new Rules();
        $draft = $rules->preset();
        $draft['steps'][0]['template_b'] = '17';
        self::assertSame($draft, $rules->validate($draft));
        $arms = [];
        for ($i = 0; $i < 100; ++$i) {
            $key = hash('sha256', (string)$i);
            $arms[] = \KramKit\AbandonedCartRecovery\Model\Campaign\TemplateTest::arm($key, 1, 5, 0);
        }
        self::assertContains('A', $arms);
        self::assertContains('B', $arms);
        self::assertSame($arms[99], \KramKit\AbandonedCartRecovery\Model\Campaign\TemplateTest::arm($key, 1, 5, 0));
        $draft['steps'][0]['channel'] = 'sms';
        $this->expectException(\DomainException::class);
        $rules->validate($draft);
    }

    public function testDuplicateTemplatesAreRejected(): void
    {
        $rules = new Rules();
        $draft = $rules->preset();
        $draft['steps'][0]['template_b'] = $draft['steps'][0]['template'];
        $this->expectException(\DomainException::class);
        $rules->validate($draft);
    }

    public function testPresetsAndConditions(): void
    {
        $rules = new Rules();
        $preset = $rules->preset(true);
        self::assertSame($preset, $rules->validate($preset));
        $preset['conditions'] = [
            'website' => '2', 'group' => '3', 'product' => '11, 9, 11', 'category' => '12,13',
            'currency' => 'EUR', 'min_value' => '10.3000', 'max_value' => '40', 'min_items' => 2,
        ];
        $conditions = $rules->validate($preset)['conditions'];
        self::assertSame([9, 11], $conditions['product']);
        $quote = [
            'website' => 2, 'group' => 3, 'product' => [11, 16], 'category' => [12],
            'quote_currency_code' => 'EUR', 'subtotal' => 10.3, 'items_qty' => 2,
        ];
        self::assertTrue($rules->matches($conditions, $quote));
        foreach (['group' => 2, 'category' => [5], 'subtotal' => 10.29, 'quote_currency_code' => 'USD'] as $key => $value) {
            self::assertFalse($rules->matches($conditions, array_replace($quote, [$key => $value])));
        }
    }

    public function testRejectsForwardBranchToDisabledStep(): void
    {
        $rules = new Rules();
        $preset = $rules->preset();
        $preset['steps'][0]['next'] = 1;
        $this->expectException(\DomainException::class);
        $rules->validate($preset);
    }

    public function testRejectsAnUnreachableEmailStep(): void
    {
        $rules = new Rules();
        $preset = $rules->preset(true);
        $preset['steps'][0]['next'] = -1;
        $this->expectException(\DomainException::class);
        $rules->validate($preset);
    }

    public function testRejectsAnInitialCoupon(): void
    {
        $rules = new Rules();
        $settings = $rules->preset();
        $settings['steps'][0]['rule_id'] = 4;
        $this->expectException(\DomainException::class);
        $rules->validate($settings);
    }

    public function testSkippedAndRepeatedLocalHoursUseRealUtcInstants(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        self::assertSame(strtotime('2026-03-08T07:00:00Z'), QuietHours::nextAllowed(
            strtotime('2026-03-08T06:45:00Z'), $zone, '21:00', '02:30'
        ));
        $first = strtotime('2026-11-01T05:10:00Z');
        $second = strtotime('2026-11-01T06:10:00Z');
        self::assertSame(strtotime('2026-11-01T05:30:00Z'), QuietHours::nextAllowed($first, $zone, '00:00', '01:30'));
        self::assertSame(strtotime('2026-11-01T06:30:00Z'), QuietHours::nextAllowed($second, $zone, '00:00', '01:30'));
        self::assertSame($second, QuietHours::nextAllowed($second, $zone, '00:00', '00:00'));
    }

    public function testLinksAreBoundToPurposeAndStoreAndRecipientFingerprintIsCaseInsensitive(): void
    {
        $config = $this->createMock(DeploymentConfig::class);
        $config->method('get')->with('crypt/key')->willReturn('test-key rotated-key');
        $signatures = new Signatures($config);
        $key = $signatures->recipient('Shopper@example.invalid');
        self::assertSame($key, $signatures->recipient('shopper@example.invalid'));
        $token = $signatures->token('unsubscribe', 1, $key);
        self::assertSame($key, $signatures->identify('unsubscribe', 1, $token));
        self::assertNull($signatures->identify('resume', 1, $token));
        self::assertNull($signatures->identify('unsubscribe', 2, $token));
        self::assertNull($signatures->identify('unsubscribe', 1, substr($token, 1)));
    }
}
