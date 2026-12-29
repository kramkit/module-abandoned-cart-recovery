<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel\Direct;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use KramKit\AbandonedCartRecovery\Model\Channel\Protocol;
use KramKit\AbandonedCartRecovery\Model\Channel\Transport;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush as PushClient;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;

class WebPush
{
    private const MAX_SUBSCRIPTION_BYTES = 2048;
    private const MAX_ENDPOINT_BYTES = 1024;
    // A 4096-byte push body includes the 86-byte aes128gcm header, delimiter and 16-byte tag.
    private const MAX_PAYLOAD_BYTES = 3993;
    private const VERIFICATION_TTL = 900;
    private const CAMPAIGN_TTL = 86400;

    public function __construct(private readonly Transport $transport)
    {
    }

    public static function valid(#[\SensitiveParameter] array $config): bool
    {
        return class_exists(PushClient::class) && self::auth($config) !== null;
    }

    public static function destination(#[\SensitiveParameter] string $input): ?string
    {
        $subscription = self::subscription($input);
        return $subscription === null ? null : json_encode($subscription, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array{public_key:string, private_key:string} */
    public static function generateKeys(): array
    {
        try {
            $keys = VAPID::createVapidKeys();
            return ['public_key' => $keys['publicKey'], 'private_key' => $keys['privateKey']];
        } catch (\Throwable) {
            throw new \RuntimeException('Web Push keys could not be generated.');
        }
    }

    /** @return array{status:int, retry_after:string} */
    public function send(#[\SensitiveParameter] array $config, #[\SensitiveParameter] array $payload): array
    {
        $auth = self::auth($config);
        $destination = $payload['destination'] ?? null;
        $subscription = is_string($destination) ? self::subscription($destination) : null;
        $notification = self::notification($payload);
        if ($auth === null || $subscription === null || $notification === null) {
            return ['status' => 400, 'retry_after' => ''];
        }
        $ttl = $notification['purpose'] === 'verification' ? self::VERIFICATION_TTL : self::CAMPAIGN_TTL;
        if (isset($payload['expires_at']) && is_int($payload['expires_at'])) {
            $now = time();
            if ($payload['expires_at'] <= $now) {
                return ['status' => 400, 'retry_after' => ''];
            }
            $ttl = min($ttl, $payload['expires_at'] - $now);
        }

        try {
            $body = json_encode($notification, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException) {
            return ['status' => 400, 'retry_after' => ''];
        }
        if (strlen($body) > self::MAX_PAYLOAD_BYTES) {
            return ['status' => 413, 'retry_after' => ''];
        }

        $endpoint = $subscription['endpoint'];
        $transport = $this->transport;
        $handler = static function (RequestInterface $request) use ($endpoint, $transport): PromiseInterface {
            if ($request->getMethod() !== 'POST' || (string)$request->getUri() !== $endpoint) {
                throw new \UnexpectedValueException('The Web Push request is invalid.');
            }
            $headers = [];
            foreach ($request->getHeaders() as $name => $values) {
                $headers[] = $name . ': ' . implode(', ', $values);
            }
            $result = $transport->request($endpoint, $headers, (string)$request->getBody());
            $retryAfter = self::retryAfter($result['retry_after']);
            return Create::promiseFor(new Response(
                $result['status'],
                $retryAfter === '' ? [] : ['Retry-After' => $retryAfter]
            ));
        };

        try {
            $client = new PushClient(
                ['VAPID' => $auth],
                ['TTL' => $ttl, 'urgency' => $notification['purpose'] === 'verification' ? 'high' : 'normal'],
                null,
                ['handler' => $handler, 'allow_redirects' => false, 'http_errors' => false],
                new NullLogger()
            );
            $report = $client->sendOneNotification(Subscription::create($subscription + [
                'contentEncoding' => ContentEncoding::aes128gcm
            ]), $body);
            $response = $report->getResponse();
            return [
                'status' => $report->isSubscriptionExpired() ? 410 : ($response?->getStatusCode() ?? 0),
                'retry_after' => $response?->getHeaderLine('Retry-After') ?? ''
            ];
        } catch (\Throwable) {
            return ['status' => 0, 'retry_after' => ''];
        }
    }

    /** @return array{subject:string, publicKey:string, privateKey:string}|null */
    private static function auth(#[\SensitiveParameter] array $config): ?array
    {
        $subject = $config['subject'] ?? null;
        if (!is_string($subject)) {
            return null;
        }
        $subject = trim($subject);
        if (!self::validSubject($subject)) {
            return null;
        }
        $publicKey = self::keyBytes($config['public_key'] ?? null, 65);
        $privateKey = self::keyBytes($config['private_key'] ?? null, 32);
        if ($publicKey === null || $publicKey[0] !== "\x04" || $privateKey === null
            || $privateKey === str_repeat("\0", 32)
        ) {
            return null;
        }

        $key = self::ecKey(['d' => $privateKey]);
        $details = $key ? openssl_pkey_get_details($key) : false;
        if (!isset($details['ec']['x'], $details['ec']['y'])) {
            return null;
        }
        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        if (!hash_equals($publicKey, "\x04" . $x . $y)) {
            return null;
        }
        return [
            'subject' => $subject,
            'publicKey' => self::keyString($publicKey),
            'privateKey' => self::keyString($privateKey)
        ];
    }

    private static function validSubject(string $subject): bool
    {
        if (strlen($subject) > 1024) {
            return false;
        }
        if (str_starts_with($subject, 'mailto:')) {
            return filter_var(substr($subject, 7), FILTER_VALIDATE_EMAIL) !== false;
        }
        if (!str_starts_with($subject, 'https://') || filter_var($subject, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($subject);
        return $parts !== false && isset($parts['host']) && str_contains($parts['host'], '.')
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']);
    }

    /** @return array{endpoint:string, keys:array{p256dh:string, auth:string}}|null */
    private static function subscription(#[\SensitiveParameter] string $input): ?array
    {
        if (strlen($input) > self::MAX_SUBSCRIPTION_BYTES) {
            return null;
        }
        $subscription = json_decode($input, true, 4);
        $endpoint = $subscription['endpoint'] ?? null;
        $keys = $subscription['keys'] ?? null;
        if (!is_string($endpoint) || !self::validEndpoint($endpoint) || !is_array($keys)) {
            return null;
        }
        $publicKey = self::keyBytes($keys['p256dh'] ?? null, 65);
        $auth = self::keyBytes($keys['auth'] ?? null, 16);
        if ($publicKey === null || $publicKey[0] !== "\x04" || $auth === null || $auth === str_repeat("\0", 16)
            || !self::ecKey(['x' => substr($publicKey, 1, 32), 'y' => substr($publicKey, 33)])
        ) {
            return null;
        }
        return [
            'endpoint' => $endpoint,
            'keys' => ['p256dh' => self::keyString($publicKey), 'auth' => self::keyString($auth)]
        ];
    }

    private static function validEndpoint(#[\SensitiveParameter] string $endpoint): bool
    {
        if (strlen($endpoint) > self::MAX_ENDPOINT_BYTES
            || !preg_match('~\Ahttps://([a-z0-9.-]+)(/[^\x00-\x20\x7f-\xff]*)\z~D', $endpoint, $parts)
        ) {
            return false;
        }

        [, $host, $target] = $parts;
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        return match (true) {
            $host === 'fcm.googleapis.com' =>
                (bool)preg_match('~\A/(?:wp|fcm/send)/[a-zA-Z0-9:_=-]+\z~D', $target),
            $host === 'updates.push.services.mozilla.com' =>
                (bool)preg_match('~\A/(?:wpush/v[12]|push)/[a-zA-Z0-9_=-]+\z~D', $target),
            (bool)preg_match('/\A' . $label . '\.push\.apple\.com\z/D', $host) =>
                (bool)preg_match('~\A/[a-zA-Z0-9_=-]+\z~D', $target),
            (bool)preg_match('/\A' . $label . '\.notify\.windows\.com\z/D', $host) =>
                (bool)preg_match('~\A/w/\?token=(?:[a-zA-Z0-9_+/=-]|%(?:2[BbFf]|3[Dd]))+\z~D', $target),
            default => false
        };
    }

    private static function ecKey(#[\SensitiveParameter] array $coordinates): \OpenSSLAsymmetricKey|false
    {
        return @openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'ec' => ['curve_name' => 'prime256v1'] + $coordinates
        ]);
    }

    private static function keyBytes(#[\SensitiveParameter] mixed $value, int $length): ?string
    {
        if (!is_string($value) || strlen($value) > 88 || !preg_match('/\A[A-Za-z0-9_-]+={0,2}\z/D', $value)) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return $decoded !== false && strlen($decoded) === $length && self::keyString($decoded) === rtrim($value, '=')
            ? $decoded : null;
    }

    private static function keyString(#[\SensitiveParameter] string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function notification(#[\SensitiveParameter] array $payload): ?array
    {
        $purpose = $payload['purpose'] ?? '';
        if ($purpose === 'verification') {
            $code = $payload['code'] ?? null;
            if (is_string($code) && preg_match('/\A[A-F0-9]{10}\z/D', $code)) {
                return [
                    'purpose' => $purpose,
                    'code' => $code,
                    'title' => (string)__('Verify browser notifications'),
                    'body' => (string)__('Your verification code is %1.', $code)
                ];
            }
        }
        $text = $payload['text'] ?? null;
        $returnUrl = $payload['return_url'] ?? null;
        $unsubscribeUrl = $payload['unsubscribe_url'] ?? null;
        if ($purpose === 'campaign' && is_string($text) && is_string($returnUrl) && is_string($unsubscribeUrl)
            && Protocol::message($text, $returnUrl, $unsubscribeUrl)
        ) {
            return [
                'purpose' => $purpose,
                'text' => $text,
                'title' => (string)__('Your cart is waiting'),
                'body' => mb_strimwidth($text, 0, 180, '…', 'UTF-8'),
                'return_url' => $returnUrl,
                'unsubscribe_url' => $unsubscribeUrl,
                'unsubscribe_label' => (string)__('Unsubscribe')
            ];
        }
        return null;
    }

    private static function retryAfter(string $header): string
    {
        $format = '/\A(?:[0-9]{1,10}|[A-Z][a-z]{2}, [0-9]{2} [A-Z][a-z]{2} [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT)\z/D';
        return preg_match($format, $header) ? $header : '';
    }
}
