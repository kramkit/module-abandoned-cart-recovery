<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Test\Unit;

use KramKit\AbandonedCartRecovery\Model\Channel\{Protocol, Transport};
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Model/Channel/Protocol.php';
require_once dirname(__DIR__, 2) . '/Model/Channel/Transport.php';

final class ChannelTransportTest extends TestCase
{
    public function testLegacyRelayStillSignsItsExactBytesAndDiscardsResponseContent(): void
    {
        $transport = new class extends Transport {
            public array $call;
            public function request(string $url, array $headers, string $body): array
            {
                $this->call = compact('url', 'headers', 'body');
                return ['status' => 202, 'retry_after' => '', 'body' => 'private'];
            }
        };
        $url = 'https://relay.example.com/recovery';
        $key = str_repeat('k', 32);
        $json = '{"version":1,"destination":"+12025550113"}';
        self::assertSame(['status' => 202, 'retry_after' => ''], $transport->post($url, $key, 'test', $json));
        $call = $transport->call;
        self::assertSame($json, $call['body']);
        self::assertSame($url, $call['url']);
        self::assertContains('Idempotency-Key: test', $call['headers']);
        $time = substr($call['headers'][2], strlen('X-KramKit-Timestamp: '));
        self::assertSame('X-KramKit-Signature: ' . Protocol::sign('dispatch', $key, $time, $json), $call['headers'][3]);
        $this->expectException(\UnexpectedValueException::class);
        $transport->post($url . '?token=example', $key, 'test', $json);
    }

    public function testMalformedProviderRequestsStopBeforeDnsAndEmptyResolutionNeverSends(): void
    {
        $transport = new class extends Transport {
            public array $hosts = [];
            protected function addresses(string $host): array
            {
                $this->hosts[] = $host;
                return [];
            }
        };
        foreach ([
            ['http://api.twilio.com/', []],
            ['https://api.twilio.com:8443/', []],
            ['https://api.twilio.com/', ["Authorization: Bearer demo\r\nExtra: header"]],
            ['https://fcm.googleapis.com/wp/a#anchor', []],
            ['https://fcm.googleapis.com/wp/a?bad value', []]
        ] as [$url, $headers]) {
            try {
                $transport->request($url, $headers, '');
                self::fail('Malformed request was accepted.');
            } catch (\UnexpectedValueException) {
                self::assertSame([], $transport->hosts);
            }
        }
        try {
            $transport->request('https://wns2-db5p.notify.windows.com/w/?token=fixture', [], 'fixture');
            self::fail('Empty DNS resolution must stop the operation.');
        } catch (\UnexpectedValueException) {
            self::assertSame(['wns2-db5p.notify.windows.com'], $transport->hosts);
        }
    }
}
