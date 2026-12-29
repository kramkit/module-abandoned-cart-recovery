<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

class Protocol
{
    private const HTTP_DATE = 'D, d M Y H:i:s \G\M\T';
    public const MAX_FEEDBACK_BYTES = 4096;
    public const SIGNATURE_WINDOW = 300;

    public static function isRelayUrl(string $url): bool
    {
        if (!preg_match('~\Ahttps://([a-z0-9.-]+)(?:/[^?#\x00-\x20\\\\]*)?\z~D', $url, $parts)
            || strlen($url) > 1024
        ) {
            return false;
        }
        $host = $parts[1];
        return str_contains($host, '.') && !str_ends_with($host, '.')
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && preg_match('/\.[a-z][a-z0-9-]*\z/D', $host) === 1;
    }

    public static function endpoint(string $channel, string $input, string $provider = 'relay'): ?string
    {
        $input = trim($input);
        if ($channel === 'push' && $provider === 'webpush') {
            return Direct\WebPush::destination($input);
        }
        if ($channel === 'push' && $provider === 'firebase') {
            return Direct\Firebase::destination($input);
        }
        return match ($channel) {
            'sms', 'whatsapp' => preg_match('/\A\+[1-9][0-9]{7,14}\z/D', $input) === 1 ? $input : null,
            'push' => preg_match('/\A[A-Za-z0-9_.:~\/-]{16,512}\z/D', $input) === 1 ? $input : null,
            default => null
        };
    }

    public static function sign(string $purpose, string $secret, string $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', "kramkit-recovery-v1\n" . $purpose . "\n" . $timestamp . "\n" . $body, $secret);
    }

    public static function authentic(string $secret, string $timestamp, string $signature, string $body, int $now): bool
    {
        return $secret !== '' && strlen($body) <= self::MAX_FEEDBACK_BYTES
            && preg_match('/\A[0-9]{10}\z/D', $timestamp) && abs($now - (int)$timestamp) <= self::SIGNATURE_WINDOW
            && hash_equals(self::sign('feedback', $secret, $timestamp, $body), $signature);
    }

    public static function message(string $text, string $returnUrl, string $unsubscribeUrl): bool
    {
        return $text !== '' && strlen($text) <= 2000 && preg_match('//u', $text)
            && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text)
            && self::isShopUrl($returnUrl) && self::isShopUrl($unsubscribeUrl);
    }

    private static function isShopUrl(string $url): bool
    {
        $parts = parse_url($url);
        return strlen($url) <= 2048 && filter_var($url, FILTER_VALIDATE_URL)
            && ($parts['scheme'] ?? '') === 'https' && !isset($parts['user']) && !isset($parts['fragment']);
    }

    public static function retryAt(string $header, int $now): int
    {
        $value = trim($header);
        if (preg_match('/\A[0-9]{1,10}\z/D', $value)) {
            return $now + max(60, (int)$value);
        }
        $date = \DateTimeImmutable::createFromFormat(self::HTTP_DATE, $value, new \DateTimeZone('GMT'));
        if ($date && $date->format(self::HTTP_DATE) === $value) {
            return max($now + 60, $date->getTimestamp());
        }
        return $now + 60;
    }
}
