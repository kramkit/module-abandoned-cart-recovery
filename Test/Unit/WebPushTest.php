<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Test\Unit;

use KramKit\AbandonedCartRecovery\Model\Channel\Direct\WebPush;
use KramKit\AbandonedCartRecovery\Model\Channel\Transport;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Model/Channel/Protocol.php';
require_once dirname(__DIR__, 2) . '/Model/Channel/Transport.php';
require_once dirname(__DIR__, 2) . '/Model/Channel/Direct/WebPush.php';

final class WebPushTest extends TestCase
{
    private const FCM = 'https://fcm.googleapis.com/fcm/send/shopper:fixture';
    private const WNS = 'https://wns2-db5p.notify.windows.com/w/?token=fixture%2btoken%3d';

    public function testVapidKeysMustMatchAndHaveAContactSubject(): void
    {
        $config = $this->config();
        self::assertTrue(WebPush::valid($config));
        self::assertTrue(WebPush::valid(['subject' => ' https://shop.example.com/contact '] + $config));
        self::assertFalse(WebPush::valid(['subject' => 'mailto:missing-domain'] + $config));
        self::assertFalse(WebPush::valid(['subject' => 'https://user@shop.example.com'] + $config));
        self::assertFalse(WebPush::valid(['private_key' => WebPush::generateKeys()['private_key']] + $config));
        self::assertFalse(WebPush::valid(['private_key' => 'wrong'] + $config));
    }

    public function testOnlyBrowserPushDestinationsAreCanonicalized(): void
    {
        $keys = $this->subscriptionKeys();
        foreach ([
            self::FCM,
            'https://fcm.googleapis.com/wp/shopping-token',
            'https://updates.push.services.mozilla.com/wpush/v2/shopping-token',
            'https://web.push.apple.com/shopping-token',
            self::WNS
        ] as $endpoint) {
            $input = json_encode(['keys' => $keys, 'expirationTime' => null, 'endpoint' => $endpoint], JSON_THROW_ON_ERROR);
            $canonical = WebPush::destination($input);
            self::assertNotNull($canonical);
            self::assertSame($canonical, WebPush::destination($canonical));
            self::assertSame(['endpoint' => $endpoint, 'keys' => $keys], json_decode($canonical, true, 4, JSON_THROW_ON_ERROR));
        }

        foreach ([
            'http://fcm.googleapis.com/fcm/send/shopping-token',
            'https://fcm.googleapis.com:443/fcm/send/shopping-token',
            'https://fcm.googleapis.com@localhost/fcm/send/shopping-token',
            'https://user@fcm.googleapis.com/fcm/send/shopping-token',
            'https://fcm.googleapis.com.example.com/fcm/send/shopping-token',
            'https://fcm.googleapis.com./fcm/send/shopping-token',
            'https://fcm.googleapis.com/fcm/send/..',
            'https://fcm.googleapis.com/fcm/send/shopping-token?extra=value',
            'https://fcm.googleapis.com/fcm/send/shopping-token#fragment',
            'https://fcm.googleapis.com/fcm/send/%0D%0A',
            'https://notify.windows.com.example.com/w/?token=shopping-token',
            'https://wns2-db5p.notify.windows.com/w/?token=shopping-token&extra=value',
            'https://x.web.push.apple.com/shopping-token',
            'https://192.0.2.1/fcm/send/shopping-token',
            'https://fcm.googleapis.com/fcm/send/' . str_repeat('t', 1024)
        ] as $endpoint) {
            self::assertNull(WebPush::destination(json_encode(['endpoint' => $endpoint, 'keys' => $keys], JSON_THROW_ON_ERROR)));
        }
        self::assertNull(WebPush::destination(str_repeat(' ', 2049)));
        self::assertNull(WebPush::destination('{"keys":false}'));
        self::assertNull(WebPush::destination(json_encode(['endpoint' => self::FCM, 'keys' => ['auth' => 'short'] + $keys], JSON_THROW_ON_ERROR)));
        $offCurveKey = rtrim(strtr(base64_encode("\x04" . str_repeat("\x01", 64)), '+/', '-_'), '=');
        self::assertNull(WebPush::destination(json_encode([
            'endpoint' => self::FCM,
            'keys' => ['p256dh' => $offCurveKey] + $keys
        ], JSON_THROW_ON_ERROR)));
    }

    public function testEncryptionAndVapidUseOnlyThePinnedTransport(): void
    {
        $config = $this->config();
        $transport = new WebPushTransport();
        $client = new WebPush($transport);
        $payload = [
            'destination' => $this->destination(self::WNS),
            'purpose' => 'verification',
            'code' => '01234ABCDE',
            'expires_at' => time() + 60
        ];

        self::assertSame(['status' => 201, 'retry_after' => ''], $client->send($config, $payload));
        self::assertCount(1, $transport->requests);
        [$url, $headers, $body] = $transport->requests[0];
        self::assertSame(self::WNS, $url);
        self::assertContains('Content-Encoding: aes128gcm', $headers);
        self::assertContains('Urgency: high', $headers);
        self::assertContains('Content-Length: ' . strlen($body), $headers);
        $ttl = $this->header($headers, 'TTL');
        self::assertLessThanOrEqual(60, (int)$ttl);
        self::assertGreaterThan(0, (int)$ttl);
        self::assertMatchesRegularExpression('/\Avapid t=[A-Za-z0-9_.-]+, k=' . $config['public_key'] . '\z/', $this->header($headers, 'Authorization'));
        $token = explode(', k=', $this->header($headers, 'Authorization'), 2)[0];
        $jwt = (new \Lcobucci\JWT\Encoding\JoseEncoder());
        $parsed = (new \Lcobucci\JWT\Token\Parser($jwt))->parse(substr($token, strlen('vapid t=')));
        $publicBytes = \WebPush\Base64Url::decode($config['public_key']);
        $key = \Lcobucci\JWT\Signer\Key\InMemory::plainText(\WebPush\Utils::publicKeyToPEM($publicBytes));
        self::assertTrue((new \Lcobucci\JWT\Validation\Validator())->validate(
            $parsed,
            new \Lcobucci\JWT\Validation\Constraint\SignedWith(new \Lcobucci\JWT\Signer\Ecdsa\Sha256(), $key)
        ));
        self::assertSame(['https://' . parse_url(self::WNS, PHP_URL_HOST)], $parsed->claims()->get('aud'));
        self::assertSame($config['subject'], $parsed->claims()->get('sub'));
        self::assertLessThanOrEqual(4096, strlen($body));
        self::assertGreaterThan(100, strlen($body));
        self::assertStringNotContainsString($payload['code'], $body);
        self::assertStringNotContainsString($config['private_key'], implode("\n", $headers) . $body);
    }

    public function testResponseAndPayloadFailuresKeepProviderDetailsPrivate(): void
    {
        $config = $this->config();
        $transport = new WebPushTransport();
        $client = new WebPush($transport);
        $payload = [
            'destination' => $this->destination(self::FCM),
            'purpose' => 'campaign',
            'text' => 'Café — カート',
            'return_url' => 'https://shop.example.com/cart',
            'unsubscribe_url' => 'https://shop.example.com/optout'
        ];

        foreach ([404, 410] as $status) {
            $transport->status = $status;
            self::assertSame(['status' => 410, 'retry_after' => ''], $client->send($config, $payload));
        }
        $transport->status = 429;
        $transport->retryAfter = '90';
        self::assertSame(['status' => 429, 'retry_after' => '90'], $client->send($config, $payload));
        $transport->retryAfter = 'private provider response detail';
        self::assertSame(['status' => 429, 'retry_after' => ''], $client->send($config, $payload));
        $transport->status = 307;
        self::assertSame(['status' => 307, 'retry_after' => ''], $client->send($config, $payload));
        self::assertCount(5, $transport->requests);
        self::assertStringNotContainsString($payload['text'], $transport->requests[0][2]);

        $oversize = [
            'return_url' => 'https://shop.example.com/' . str_repeat('a', 1930),
            'unsubscribe_url' => 'https://shop.example.com/' . str_repeat('a', 1930)
        ] + $payload;
        self::assertSame(['status' => 413, 'retry_after' => ''], $client->send($config, $oversize));
        self::assertSame(['status' => 400, 'retry_after' => ''], $client->send($config, ['expires_at' => time() - 1] + $payload));
        self::assertSame(['status' => 400, 'retry_after' => ''], $client->send($config, ['purpose' => 'invalid'] + $payload));
        self::assertSame(['status' => 400, 'retry_after' => ''], $client->send($config, ['destination' => '{}'] + $payload));
        self::assertCount(5, $transport->requests);

        $transport->fails = true;
        self::assertSame(['status' => 0, 'retry_after' => ''], $client->send($config, $payload));
    }

    private function config(): array
    {
        return ['subject' => 'mailto:push@example.com'] + WebPush::generateKeys();
    }

    private function subscriptionKeys(): array
    {
        return [
            'p256dh' => WebPush::generateKeys()['public_key'],
            'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')
        ];
    }

    private function destination(string $endpoint): string
    {
        return WebPush::destination(json_encode([
            'endpoint' => $endpoint,
            'keys' => $this->subscriptionKeys()
        ], JSON_THROW_ON_ERROR));
    }

    private function header(array $headers, string $name): string
    {
        foreach ($headers as $header) {
            if (str_starts_with($header, $name . ': ')) {
                return substr($header, strlen($name) + 2);
            }
        }
        self::fail('Missing header ' . $name);
    }
}

final class WebPushTransport extends Transport
{
    public array $requests = [];
    public int $status = 201;
    public string $retryAfter = '';
    public bool $fails = false;

    public function request(string $url, array $headers, string $body): array
    {
        if ($this->fails) {
            throw new \RuntimeException('Private request details.');
        }
        $this->requests[] = [$url, $headers, $body];
        return ['status' => $this->status, 'retry_after' => $this->retryAfter, 'body' => 'Private provider response body.'];
    }
}
