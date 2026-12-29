<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Test\Unit;

use KramKit\AbandonedCartRecovery\Model\Channel\Direct\Firebase;
use KramKit\AbandonedCartRecovery\Model\Channel\Transport;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Model/Channel/Protocol.php';
require_once dirname(__DIR__, 2) . '/Model/Channel/Transport.php';
require_once dirname(__DIR__, 2) . '/Model/Channel/Direct/Firebase.php';

final class FirebaseTest extends TestCase
{
    private const PROJECT = 'merchant-push';
    private const RECIPIENT = 'app-a:synthetic-firebase-registration';
    private const SERVICE_ACCOUNT = 'cart-recovery@merchant-push.iam.gserviceaccount.com';
    private const OAUTH_URL = 'https://oauth2.googleapis.com/token';
    private const FCM_URL = 'https://fcm.googleapis.com/v1/projects/merchant-push/messages:send';

    private static string $privateKey;
    private static string $publicKey;

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $privateKey));
        self::$privateKey = $privateKey;
        self::$publicKey = openssl_pkey_get_details($key)['key'];
    }

    public function testValidatesCredentialsAndOpaqueRegistrationTokens(): void
    {
        $config = self::config();
        self::assertTrue(Firebase::valid($config));
        self::assertTrue(Firebase::valid(array_replace($config, ['private_key' => self::$privateKey])));
        self::assertFalse(Firebase::valid(array_replace($config, ['project_id' => '../arbitrary'])));
        self::assertFalse(Firebase::valid(array_replace($config, ['client_email' => "wrong@example.com\r\ntrash"])));
        self::assertFalse(Firebase::valid(array_replace($config, ['private_key' => 'file:///private/key.pem'])));
        self::assertFalse(Firebase::valid(array_replace($config, ['private_key' => self::$publicKey])));
        self::assertFalse(Firebase::valid(array_replace($config, [
            'private_key' => "-----BEGIN PRIVATE KEY-----\nZm9v\n-----END PRIVATE KEY-----"
        ])));
        self::assertSame(self::RECIPIENT, Firebase::destination(' ' . self::RECIPIENT . "\t"));
        self::assertSame(str_repeat('x', 4096), Firebase::destination(str_repeat('x', 4096)));
        self::assertNull(Firebase::destination(str_repeat('x', 4097)));
        self::assertNull(Firebase::destination('abc def'));
        self::assertNull(Firebase::destination('{"endpoint":"https://push.example.com/devices/r1","keys":{}}'));
    }

    public function testSignsGoogleAssertionAndSendsCampaignAndVerification(): void
    {
        $transport = self::transport([self::oauth(), self::accepted(), self::accepted()]);
        $firebase = new Firebase($transport);
        $now = time();
        $expiresAt = $now + 180;
        $result = ['status' => 200, 'retry_after' => ''];
        $campaign = self::campaign() + ['expires_at' => $expiresAt];
        self::assertSame($result, $firebase->send(self::config(), $campaign));
        self::assertSame($result, $firebase->send(self::config(), [
            'purpose' => 'verification',
            'code' => 'A1B2C3D4E5',
            'destination' => self::RECIPIENT,
            'expires_at' => $expiresAt
        ]));
        self::assertCount(3, $transport->requests);

        $oauth = $transport->requests[0];
        self::assertSame(self::OAUTH_URL, $oauth['url']);
        self::assertSame(['Content-Type: application/x-www-form-urlencoded'], $oauth['headers']);
        parse_str($oauth['body'], $form);
        self::assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type']);
        [$header, $claims, $signature] = explode('.', $form['assertion']);
        self::assertSame(['alg' => 'RS256', 'typ' => 'JWT'], json_decode(self::decodeBase64Url($header), true));
        $claimsJson = json_decode(self::decodeBase64Url($claims), true);
        self::assertSame(self::SERVICE_ACCOUNT, $claimsJson['iss']);
        self::assertSame('https://www.googleapis.com/auth/firebase.messaging', $claimsJson['scope']);
        self::assertSame(self::OAUTH_URL, $claimsJson['aud']);
        self::assertGreaterThanOrEqual($now, $claimsJson['iat']);
        self::assertLessThanOrEqual(time(), $claimsJson['iat']);
        self::assertSame(3600, $claimsJson['exp'] - $claimsJson['iat']);
        self::assertSame(1, openssl_verify(
            $header . '.' . $claims,
            self::decodeBase64Url($signature),
            self::$publicKey,
            OPENSSL_ALGO_SHA256
        ));

        $request = $transport->requests[1];
        self::assertSame(self::FCM_URL, $request['url']);
        self::assertSame(
            ['Content-Type: application/json', 'Authorization: Bearer signed-oauth-token'],
            $request['headers']
        );
        $message = json_decode($request['body'], true)['message'];
        self::assertSame(self::RECIPIENT, $message['token']);
        self::assertSame(['title' => 'Cart reminder', 'body' => $campaign['text']], $message['notification']);
        self::assertSame([
            'purpose' => 'campaign',
            'return_url' => $campaign['return_url'],
            'unsubscribe_url' => $campaign['unsubscribe_url']
        ], $message['data']);
        self::assertSame((string)$expiresAt, $message['apns']['headers']['apns-expiration']);
        self::assertSame($message['webpush']['headers']['TTL'] . 's', $message['android']['ttl']);
        self::assertLessThanOrEqual(180, (int)$message['webpush']['headers']['TTL']);
        self::assertGreaterThan(0, (int)$message['webpush']['headers']['TTL']);

        $message = json_decode($transport->requests[2]['body'], true)['message'];
        self::assertStringContainsString('A1B2C3D4E5', $message['notification']['body']);
        self::assertSame(['purpose' => 'verification', 'code' => 'A1B2C3D4E5'], $message['data']);
    }

    public function testOnlyTypedUnregisteredErrorsMarkTheDestinationGone(): void
    {
        $transport = self::transport([
            self::oauth(),
            self::response(404, '{"error":{"status":"NOT_FOUND"}}'),
            self::response(404, '{"error":{"details":[{"errorCode":"UNREGISTERED"}]}}'),
            self::response(404, json_encode(['error' => ['details' => [[
                '@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
                'errorCode' => 'UNREGISTERED'
            ]]]], JSON_THROW_ON_ERROR)),
            self::response(410, ''),
            self::response(429, '', '120'),
            self::response(200, '{"success":true}'),
            self::response(200, 'not JSON'),
            self::response(202, self::accepted()['body']),
            self::response(503, '{"error":{"message":"synthetic secret"}}', '180'),
            new \RuntimeException('synthetic secret')
        ]);
        $firebase = new Firebase($transport);
        $expected = [
            [404, ''], [404, ''], [410, ''], [404, ''], [429, '120'], [0, ''], [0, ''], [0, ''], [503, '180'], [0, '']
        ];
        $this->assertResults($firebase, $expected);
    }

    public function testOAuthFailuresAndInvalidMessagesCannotReachFirebase(): void
    {
        $transport = self::transport([
            self::response(403, '{"error_description":"synthetic secret"}'),
            self::response(410, ''),
            self::response(429, '', '180'),
            self::response(200, '{"expires_in":3600,"token_type":"Bearer","access_token":"bad\r\nheader"}')
        ]);
        $firebase = new Firebase($transport);
        $this->assertResults($firebase, [[403, ''], [404, ''], [429, '180'], [0, '']]);
        $invalid = ['status' => 400, 'retry_after' => ''];
        $expired = array_replace(self::campaign(), ['expires_at' => time() - 1]);
        self::assertSame($invalid, $firebase->send(self::config(), $expired));
        self::assertSame($invalid, $firebase->send(self::config(), array_replace(self::campaign(), [
            'text' => str_repeat('a', 1800),
            'return_url' => 'https://example.com/' . str_repeat('a', 1600),
            'unsubscribe_url' => 'https://example.com/' . str_repeat('a', 1600)
        ])));
        $invalidConfig = array_replace(self::config(), ['private_key' => 'bad']);
        self::assertSame($invalid, $firebase->send($invalidConfig, self::campaign()));
        self::assertSame(array_fill(0, 4, self::OAUTH_URL), array_column($transport->requests, 'url'));
    }

    public function testRefreshesAuthorizationOnCredentialChangeAndRejection(): void
    {
        $transport = self::transport([
            self::oauth(), self::accepted(), self::oauth(), self::response(401, ''), self::oauth(), self::accepted()
        ]);
        $firebase = new Firebase($transport);
        $other = array_replace(self::config(), ['client_email' => 'rotated@merchant-push.iam.gserviceaccount.com']);
        self::assertSame(200, $firebase->send(self::config(), self::campaign())['status']);
        self::assertSame(401, $firebase->send($other, self::campaign())['status']);
        self::assertSame(200, $firebase->send($other, self::campaign())['status']);
        self::assertSame([
            self::OAUTH_URL, self::FCM_URL, self::OAUTH_URL, self::FCM_URL, self::OAUTH_URL, self::FCM_URL
        ], array_column($transport->requests, 'url'));
    }

    private function assertResults(Firebase $firebase, array $expected): void
    {
        foreach ($expected as [$status, $retryAfter]) {
            self::assertSame(
                ['status' => $status, 'retry_after' => $retryAfter],
                $firebase->send(self::config(), self::campaign())
            );
        }
    }

    private static function decodeBase64Url(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/'), true);
    }

    private static function config(): array
    {
        return [
            'project_id' => self::PROJECT,
            'client_email' => self::SERVICE_ACCOUNT,
            'private_key' => str_replace("\n", '\\n', self::$privateKey)
        ];
    }

    private static function campaign(): array
    {
        return [
            'purpose' => 'campaign',
            'destination' => self::RECIPIENT,
            'text' => 'Café — カート',
            'return_url' => 'https://store.example.com/cart',
            'unsubscribe_url' => 'https://store.example.com/optout'
        ];
    }

    private static function oauth(): array
    {
        return self::response(200, '{"access_token":"signed-oauth-token","token_type":"Bearer","expires_in":3600}');
    }

    private static function accepted(): array
    {
        return self::response(200, '{"name":"projects/merchant-push/messages/0:1500415314455276%31bd1c96"}');
    }

    private static function response(int $status, string $body, string $retryAfter = ''): array
    {
        return ['status' => $status, 'retry_after' => $retryAfter, 'body' => $body];
    }

    private static function transport(array $responses): Transport
    {
        return new class ($responses) extends Transport {
            public array $requests = [];

            public function __construct(private array $responses)
            {
            }

            public function request(string $url, array $headers, string $body): array
            {
                $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
                $response = array_shift($this->responses);
                if ($response instanceof \Throwable) {
                    throw $response;
                }
                return $response ?? throw new \LogicException('An unexpected request was made.');
            }
        };
    }
}
