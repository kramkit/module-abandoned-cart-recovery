<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel\Direct;

use KramKit\AbandonedCartRecovery\Model\Channel\Protocol;
use KramKit\AbandonedCartRecovery\Model\Channel\Transport;

class Firebase
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const MESSAGE_URL = 'https://fcm.googleapis.com/v1/projects/%s/messages:send';
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const TOKEN_LIFETIME = 3600;
    private const MAX_MESSAGE_LIFETIME = 2419200;
    private const MAX_PAYLOAD_BYTES = 4096;

    /** @var array{key:string, token:string, refresh_at:int}|null */
    private ?array $accessToken = null;

    public function __construct(private readonly Transport $transport)
    {
    }

    public static function valid(#[\SensitiveParameter] array $config): bool
    {
        return self::credentials($config) !== null;
    }

    public static function destination(#[\SensitiveParameter] string $input): ?string
    {
        $token = trim($input, " \t\r\n");
        return preg_match('/\A[\x21-\x7e]{1,4096}\z/D', $token) === 1
            && strpbrk($token, '"{}[]') === false ? $token : null;
    }

    /** @return array{status:int, retry_after:string} */
    public function send(#[\SensitiveParameter] array $config, #[\SensitiveParameter] array $payload): array
    {
        $now = time();
        $expiresAt = $payload['expires_at'] ?? $now + 900;
        $message = self::message($payload);
        $credentials = self::credentials($config);
        if ($message === null || $credentials === null || !is_int($expiresAt) || $expiresAt <= $now) {
            return ['status' => 400, 'retry_after' => ''];
        }

        try {
            $auth = $this->authorize($credentials);
            if (!isset($auth['token'])) {
                return ['status' => $auth['status'], 'retry_after' => $auth['retry_after']];
            }
            $now = time();
            if ($expiresAt <= $now) {
                return ['status' => 400, 'retry_after' => ''];
            }
            $ttl = min(self::MAX_MESSAGE_LIFETIME, $expiresAt - $now);
            $message['android'] = ['ttl' => $ttl . 's'];
            $message['apns'] = ['headers' => ['apns-expiration' => (string)($now + $ttl)]];
            $message['webpush'] = ['headers' => ['TTL' => (string)$ttl]];
            $body = json_encode(['message' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($body === false) {
                return ['status' => 400, 'retry_after' => ''];
            }
            $response = $this->transport->request(
                sprintf(self::MESSAGE_URL, $credentials['project']),
                ['Content-Type: application/json', 'Authorization: Bearer ' . $auth['token']],
                $body
            );
        } catch (\Throwable) {
            return ['status' => 0, 'retry_after' => ''];
        }

        $status = $response['status'];
        if ($status === 401) {
            $this->accessToken = null;
        }
        return ['status' => self::sendStatus($status, $response['body']), 'retry_after' => $response['retry_after']];
    }

    /** @return array{project:string, email:string, key:\OpenSSLAsymmetricKey, fingerprint:string}|null */
    private static function credentials(#[\SensitiveParameter] array $config): ?array
    {
        $project = $config['project_id'] ?? null;
        $email = $config['client_email'] ?? null;
        $pem = $config['private_key'] ?? null;
        if (!extension_loaded('openssl')
            || !is_string($project) || !preg_match('/\A(?:[a-z][a-z0-9-]{4,28}[a-z0-9]|[1-9]\d{0,19})\z/D', $project)
            || !is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !is_string($pem) || strlen($pem) > 8192
        ) {
            return null;
        }
        $pem = trim(str_replace(['\\r\\n', '\\n', "\r\n"], "\n", $pem));
        $pemPattern = '~\A-----BEGIN ((?:RSA )?)PRIVATE KEY-----\n[A-Za-z0-9+/=\n]+\n-----END \1PRIVATE KEY-----\z~D';
        if (!preg_match($pemPattern, $pem)) {
            return null;
        }
        $key = openssl_pkey_get_private($pem);
        $details = $key !== false ? openssl_pkey_get_details($key) : false;
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048) {
            return null;
        }
        return [
            'project' => $project,
            'email' => $email,
            'key' => $key,
            'fingerprint' => hash('sha256', $email . "\n" . $pem)
        ];
    }

    /** @return array{token:string, notification:array<string,string>, data:array<string,string>}|null */
    private static function message(#[\SensitiveParameter] array $payload): ?array
    {
        $destination = $payload['destination'] ?? null;
        $purpose = $payload['purpose'] ?? null;
        $token = is_string($destination) ? self::destination($destination) : null;
        if ($token === null) {
            return null;
        }
        if ($purpose === 'verification') {
            $code = $payload['code'] ?? null;
            if (!is_string($code) || !preg_match('/\A[A-F0-9]{10}\z/D', $code)) {
                return null;
            }
            $notification = [
                'title' => (string)__('Cart notification verification'),
                'body' => (string)__('Your cart notification verification code is %1.', $code)
            ];
            $data = ['purpose' => $purpose, 'code' => $code];
        } elseif ($purpose === 'campaign') {
            $text = $payload['text'] ?? null;
            $returnUrl = $payload['return_url'] ?? null;
            $unsubscribeUrl = $payload['unsubscribe_url'] ?? null;
            if (!is_string($text) || !is_string($returnUrl) || !is_string($unsubscribeUrl)
                || !Protocol::message($text, $returnUrl, $unsubscribeUrl)
            ) {
                return null;
            }
            $notification = ['title' => (string)__('Cart reminder'), 'body' => $text];
            $data = ['purpose' => $purpose, 'return_url' => $returnUrl, 'unsubscribe_url' => $unsubscribeUrl];
        } else {
            return null;
        }

        $content = $notification + $data;
        if (strlen(implode('', array_keys($content))) + strlen(implode('', $content)) > self::MAX_PAYLOAD_BYTES) {
            return null;
        }
        return ['token' => $token, 'notification' => $notification, 'data' => $data];
    }

    /** @return array{token:string}|array{status:int, retry_after:string} */
    private function authorize(#[\SensitiveParameter] array $credentials): array
    {
        $now = time();
        $fingerprint = $credentials['fingerprint'];
        if ($this->accessToken !== null && $this->accessToken['key'] === $fingerprint
            && $this->accessToken['refresh_at'] > $now
        ) {
            return ['token' => $this->accessToken['token']];
        }
        $this->accessToken = null;

        $header = json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR);
        $claims = json_encode([
            'iss' => $credentials['email'],
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + self::TOKEN_LIFETIME
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $assertion = self::base64Url($header) . '.' . self::base64Url($claims);
        if (!openssl_sign($assertion, $signature, $credentials['key'], OPENSSL_ALGO_SHA256)) {
            return ['status' => 400, 'retry_after' => ''];
        }
        $body = http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion . '.' . self::base64Url($signature)
        ], '', '&', PHP_QUERY_RFC3986);
        $response = $this->transport->request(
            self::TOKEN_URL,
            ['Content-Type: application/x-www-form-urlencoded'],
            $body
        );
        $status = $response['status'];
        if ($status !== 200) {
            $status = match (true) {
                $status >= 201 && $status < 300 => 0,
                $status === 410 => 404,
                default => $status
            };
            return ['status' => $status, 'retry_after' => $response['retry_after']];
        }

        $data = json_decode($response['body'], true, 8);
        $token = $data['access_token'] ?? null;
        $type = $data['token_type'] ?? null;
        $seconds = $data['expires_in'] ?? null;
        if (!is_string($token) || strlen($token) > 8192 || !preg_match('~\A[A-Za-z0-9._\~+/-]+=*\z~D', $token)
            || !is_string($type) || strcasecmp($type, 'Bearer') !== 0 || !is_int($seconds) || $seconds <= 0
            || isset($data['error'])
        ) {
            return ['status' => 0, 'retry_after' => ''];
        }
        if ($seconds > 60) {
            $this->accessToken = [
                'key' => $fingerprint,
                'token' => $token,
                'refresh_at' => $now + min($seconds, self::TOKEN_LIFETIME) - 60
            ];
        }
        return ['token' => $token];
    }

    private static function sendStatus(int $status, #[\SensitiveParameter] string $body): int
    {
        if ($status >= 200 && $status < 300) {
            $data = json_decode($body, true, 8);
            $name = $data['name'] ?? null;
            return $status === 200 && is_string($name) && !isset($data['error'])
                && preg_match('~\Aprojects/[a-z0-9-]+/messages/[^/\x00-\x20\x7f]+\z~D', $name) ? 200 : 0;
        }
        // Only a typed FCM response can establish that the registration is permanently invalid.
        if ($status === 404) {
            $data = json_decode($body, true, 8);
            $details = $data['error']['details'] ?? null;
            foreach (is_array($details) ? $details : [] as $detail) {
                if (($detail['@type'] ?? null) === 'type.googleapis.com/google.firebase.fcm.v1.FcmError'
                    && ($detail['errorCode'] ?? null) === 'UNREGISTERED'
                ) {
                    return 410;
                }
            }
        }
        return $status === 410 ? 404 : $status;
    }

    private static function base64Url(#[\SensitiveParameter] string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
