<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

class Transport
{
    /** @return array{status:int, retry_after:string} */
    public function post(
        string $url,
        #[\SensitiveParameter] string $secret,
        string $id,
        #[\SensitiveParameter] string $body
    ): array {
        if (!Protocol::isRelayUrl($url)) {
            throw new \UnexpectedValueException('The relay address is invalid.');
        }
        $timestamp = (string)time();
        $response = $this->request($url, [
            'Content-Type: application/json',
            'Idempotency-Key: ' . $id,
            'X-KramKit-Timestamp: ' . $timestamp,
            'X-KramKit-Signature: ' . Protocol::sign('dispatch', $secret, $timestamp, $body)
        ], $body);
        return ['status' => $response['status'], 'retry_after' => $response['retry_after']];
    }

    /** @return array{status:int, retry_after:string, body:string} */
    public function request(
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] string $body
    ): array {
        // Some browser push services use a query token. The relay contract remains path-only.
        if (strlen($url) > 1024 || preg_match('~[#\x00-\x20\\\\]~', $url)
            || !Protocol::isRelayUrl(explode('?', $url, 2)[0])
        ) {
            throw new \UnexpectedValueException('Invalid channel address.');
        }
        foreach ($headers as $header) {
            if (!is_string($header) || preg_match('/[\x00-\x1f\x7f]/', $header)) {
                throw new \UnexpectedValueException('Invalid provider header.');
            }
        }
        $host = (string)parse_url($url, PHP_URL_HOST);
        $addresses = $this->addresses($host);
        if (!$addresses) {
            throw new \UnexpectedValueException('The provider requires a public address.');
        }
        $address = str_contains($addresses[0], ':') ? '[' . $addresses[0] . ']' : $addresses[0];
        $retryAfter = '';
        $response = '';
        $curl = curl_init($url);
        if ($curl === false) {
            throw new \RuntimeException('The channel client could not start.');
        }
        try {
            if (!curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RESOLVE => [$host . ':443:' . $address],
                CURLOPT_PROXY => '',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$retryAfter): int {
                    if (stripos($line, 'Retry-After:') === 0) {
                        $retryAfter = trim(substr($line, strlen('Retry-After:'), 100));
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$response): int {
                    if (strlen($response) + strlen($chunk) > 65536) {
                        return 0;
                    }
                    $response .= $chunk;
                    return strlen($chunk);
                }
            ])) {
                throw new \RuntimeException('The channel client could not be configured.');
            }
            if (curl_exec($curl) === false) {
                throw new \RuntimeException('The channel response could not be confirmed.');
            }
            return ['status' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'retry_after' => $retryAfter, 'body' => $response];
        } finally {
            unset($curl);
        }
    }

    protected function addresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($records ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if ($ip === null) {
                continue;
            }
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
                || (str_contains($ip, ':') && !preg_match('/\A[23][0-9a-f]{3}:/iD', $ip))
                || str_starts_with(strtolower($ip), '2002:')
            ) {
                return [];
            }
            $addresses[] = $ip;
        }
        return array_values(array_unique($addresses));
    }
}
