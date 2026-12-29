<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Test\Unit;

use KramKit\AbandonedCartRecovery\Model\Binding;
use KramKit\AbandonedCartRecovery\Model\Config;
use KramKit\AbandonedCartRecovery\Model\Policy;
use Magento\Framework\App\DeploymentConfig;
use PHPUnit\Framework\TestCase;

class PolicyTest extends TestCase
{
    private Policy $policy;
    private Binding $binding;
    private int $now;
    private array $cart = [
        'entity_id' => 17, 'store_id' => 2, 'is_active' => 1, 'store_active' => 1, 'claimed' => null,
        'account_active' => 1, 'confirmation' => null, 'website_match' => true,
        'customer_id' => 7, 'customer_is_guest' => 0, 'email' => 'case@example.invalid',
        'customer_email' => null, 'ordered' => 0, 'converted_at' => null, 'reserved_order_id' => null,
        'items_count' => 1, 'items_qty' => '0.5000', 'updated_at' => '2026-04-01 08:00:00'
    ];
    private array $request;

    protected function setUp(): void
    {
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturn('test-store-key');
        $this->binding = new Binding($deployment);
        $this->policy = new Policy($this->binding);
        $this->now = strtotime('2026-04-01 10:00:00 UTC');
        $this->request = [
            'quote_id' => 17, 'store_id' => 2, 'customer_id' => 7, 'mode' => Config::LIVE,
            'requested_at' => '2026-04-01 09:00:00', 'delay_minutes' => 60,
            'status' => 'pending', 'recipient_key' => $this->binding->recipient($this->cart)
        ];
    }

    public function testDecisionBoundariesAndActivity(): void
    {
        self::assertSame('ready', $this->decide());
        self::assertSame('waiting', $this->decide(now: $this->now - 1));
        self::assertSame('waiting', $this->decide(['updated_at' => '2026-04-01 09:00:01']));
        self::assertSame('expired', $this->decide(now: $this->now - 3600 + Policy::LIFETIME));
        self::assertSame('missing', $this->policy->decision(null, $this->request, 2, 60, $this->now));
        self::assertSame('no_request', $this->policy->decision($this->cart, null, 2, 60, $this->now));
        self::assertSame('closed', $this->decide([], ['status' => 'cancelled']));
    }

    public function testNoImplicitUpgradeOrFallbackDelivery(): void
    {
        self::assertSame('preview', $this->decide([], ['mode' => 1], 1));
        self::assertSame('settings_changed', $this->decide([], ['mode' => 1]));
        self::assertSame('settings_changed', $this->decide(mode: 1));
        self::assertSame('settings_changed', $this->decide(mode: 0));
        self::assertSame('settings_changed', $this->decide(delay: 30));
        self::assertSame('settings_changed', $this->decide([], ['delay_minutes' => 0], delay: 0));
        self::assertSame('settings_changed', $this->decide([], ['mode' => 3], 3));
    }

    public function testCartAndRecipientExclusions(): void
    {
        foreach ([
            'closed' => [['claimed' => 17]],
            'inactive' => [['is_active' => 0], ['store_active' => 0]],
            'empty' => [['items_count' => 0], ['items_qty' => 0]],
            'guest' => [['customer_id' => null], ['customer_is_guest' => 1]],
            'checkout' => [['ordered' => 1], ['reserved_order_id' => '10024'], ['converted_at' => '2026-04-01 09:30:00']],
            'account' => [['email' => 'invalid'], ['customer_email' => 'other@example.invalid'], ['account_active' => 0],
                ['confirmation' => 'pending'], ['website_match' => false]],
            'changed' => [['email' => 'other@example.invalid'], ['customer_id' => 9], ['store_id' => 3], ['entity_id' => 51]]
        ] as $reason => $cases) {
            foreach ($cases as $change) {
                self::assertSame($reason, $this->decide($change), (string)array_key_first($change));
            }
        }
    }

    public function testFormIsBoundToDecisionAndRecipient(): void
    {
        $key = $this->request['recipient_key'];
        $first = $this->binding->form('request', $key, 1, 60, '');
        self::assertNotSame($first, $this->binding->form('request', $key, 2, 60, ''));
        self::assertNotSame($first, $this->binding->form('cancel', $key, 1, 60, ''));
        self::assertNotSame($first, $this->binding->form('request', $key, 1, 15, ''));
        self::assertNotSame($first, $this->binding->form('request', $key, 1, 60, 'cancelled'));
        self::assertStringNotContainsString($this->cart['email'], $first);
    }

    private function decide(array $cart = [], array $request = [], int $mode = 2, int $delay = 60, ?int $now = null): string
    {
        return $this->policy->decision($cart + $this->cart, $request + $this->request, $mode, $delay, $now ?? $this->now);
    }
}
