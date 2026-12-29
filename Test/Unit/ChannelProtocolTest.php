<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Test\Unit;

use KramKit\AbandonedCartRecovery\Model\Channel\Protocol;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Model/Channel/Protocol.php';

final class ChannelProtocolTest extends TestCase
{
    public function testFeedbackSignatureBindsRawBytesPurposeAndFreshTimestamp(): void
    {
        $key = str_repeat('f', 32);
        $clock = 1780000000;
        $body = '{"store_id":1,"status":"delivered"}';
        $timestamp = (string)$clock;
        $signature = Protocol::sign('feedback', $key, $timestamp, $body);
        self::assertTrue(Protocol::authentic($key, $timestamp, $signature, $body, $clock + 300));
        self::assertFalse(Protocol::authentic($key, $timestamp, $signature, $body . ' ', $clock));
        self::assertFalse(Protocol::authentic($key, $timestamp, $signature, $body, $clock + 301));
        self::assertFalse(Protocol::authentic($key, (string)($clock + 1), $signature, $body, $clock));
        self::assertFalse(Protocol::authentic($key, $timestamp,
            Protocol::sign('dispatch', $key, $timestamp, $body), $body, $clock));
        self::assertFalse(Protocol::authentic($key, $timestamp, $signature, str_repeat('x', 4097), $clock));
    }

    public function testRelayAcceptsAnExplicitHttpsHostnameAndPath(): void
    {
        self::assertTrue(Protocol::isRelayUrl('https://relay.example.com/api/recovery'));
        foreach ([
            'http://relay.example.com',
            'https://relay.example.com:443/',
            'https://relay.example.com@localhost/',
            'https://relay.example.com/endpoint?secret=key',
            'https://relay.example.com/endpoint#fragment',
            'https://127.0.0.1/',
            'https://2130706433/',
            'https://[::1]/',
            'https://relay.example.com/\a',
            'https://relay.example.com/invalid path'
        ] as $url) {
            self::assertFalse(Protocol::isRelayUrl($url), $url);
        }
    }

    public function testRetryAfterAndChannelInputs(): void
    {
        $clock = 1780000000;
        self::assertSame($clock + 3600, Protocol::retryAt('3600', $clock));
        self::assertSame($clock + 60, Protocol::retryAt('5', $clock));
        self::assertSame($clock + 60, Protocol::retryAt('bad', $clock));
        self::assertSame($clock + 120, Protocol::retryAt(gmdate('D, d M Y H:i:s \G\M\T', $clock + 120), $clock));
        self::assertSame('+12025550115', Protocol::endpoint('sms', ' +12025550115 '));
        self::assertSame('+447700900222', Protocol::endpoint('whatsapp', '+447700900222'));
        self::assertNull(Protocol::endpoint('sms', '12025550115'));
        self::assertNull(Protocol::endpoint('email', 'shopper@example.invalid'));
        self::assertSame('app:test-opaque-device-01', Protocol::endpoint('push', 'app:test-opaque-device-01'));
        self::assertTrue(Protocol::message('Café — カート', 'https://shop.example.com/cart', 'https://shop.example.com/optout'));
        self::assertFalse(Protocol::message('Café', 'http://shop.example.com/cart', 'https://shop.example.com/optout'));
    }
}
