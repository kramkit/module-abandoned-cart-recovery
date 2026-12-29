<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel\Direct;

use KramKit\AbandonedCartRecovery\Model\Channel\Protocol;
use KramKit\AbandonedCartRecovery\Model\Channel\Transport;

class WhatsApp
{
    private const MAX_BODY_PARAMETER_LENGTH = 900;
    private const MAX_BUTTON_URL_LENGTH = 2000;
    private const LINK_TOKEN_LENGTH = 128;
    private const REJECTION_CODES = [131030, 132000, 132001, 132012];

    public function __construct(private readonly Transport $transport)
    {
    }

    public static function valid(#[\SensitiveParameter] array $config): bool
    {
        $formats = [
            'phone_number_id' => '/\A[1-9][0-9]{0,31}\z/D',
            'access_token' => '~\A[A-Za-z0-9._\~+/-]{1,2048}={0,2}\z~D',
            'api_version' => '/\Av[1-9][0-9]{0,2}\.0\z/D',
            'language' => '/\A[a-z]{2,3}(?:_(?:[A-Z]{2}|[0-9]{3}))?\z/D',
            'verification_template' => '/\A[a-z0-9_]{1,512}\z/D',
            'campaign_template' => '/\A[a-z0-9_]{1,512}\z/D'
        ];
        foreach ($formats as $key => $pattern) {
            if (!is_string($config[$key] ?? null) || preg_match($pattern, $config[$key]) !== 1) {
                return false;
            }
        }

        return $config['verification_template'] !== $config['campaign_template']
            && self::validPrefix($config['return_url_prefix'] ?? null)
            && self::validPrefix($config['unsubscribe_url_prefix'] ?? null)
            && $config['return_url_prefix'] !== $config['unsubscribe_url_prefix'];
    }

    /** @return array{status:int, retry_after:string, error_code?:int} */
    public function send(#[\SensitiveParameter] array $config, #[\SensitiveParameter] array $payload): array
    {
        $destination = $payload['destination'] ?? null;
        if (!self::valid($config) || !is_string($destination)
            || Protocol::endpoint('whatsapp', $destination) !== $destination
        ) {
            return ['status' => 400, 'retry_after' => ''];
        }

        $template = $this->template($config, $payload);
        if ($template === null) {
            return ['status' => 400, 'retry_after' => ''];
        }

        $response = $this->transport->request(
            'https://graph.facebook.com/' . $config['api_version'] . '/' . $config['phone_number_id'] . '/messages',
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $config['access_token']
            ],
            json_encode([
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => substr($destination, 1),
                'type' => 'template',
                'template' => $template
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        $status = $response['status'];
        if (in_array($status, [400, 403], true)) {
            $result = json_decode($response['body'], true, 16);
            $error = $result['error'] ?? null;
            $code = $error['code'] ?? null;
            if (in_array($code, self::REJECTION_CODES, true) && ($error['is_transient'] ?? false) === false) {
                return ['status' => $status, 'retry_after' => '', 'error_code' => $code];
            }
        }
        if ($status >= 200 && $status < 300 && ($status !== 200 || !$this->accepted($response['body']))) {
            $status = 0;
        }

        return ['status' => $status, 'retry_after' => $status === 429 ? $response['retry_after'] : ''];
    }

    private function template(#[\SensitiveParameter] array $config, #[\SensitiveParameter] array $payload): ?array
    {
        $language = ['code' => $config['language']];
        if (($payload['purpose'] ?? '') === 'verification') {
            $code = $payload['code'] ?? null;
            if (!is_string($code) || preg_match('/\A[A-F0-9]{10}\z/D', $code) !== 1) {
                return null;
            }

            return [
                'name' => $config['verification_template'],
                'language' => $language,
                'components' => [$this->body($code), $this->button('0', $code)]
            ];
        }

        $text = $payload['text'] ?? null;
        $returnUrl = $payload['return_url'] ?? null;
        $unsubscribeUrl = $payload['unsubscribe_url'] ?? null;
        if (($payload['purpose'] ?? '') !== 'campaign' || !is_string($text) || trim($text) === ''
            || !is_string($returnUrl) || !is_string($unsubscribeUrl)
            || !Protocol::message($text, $returnUrl, $unsubscribeUrl)
            || mb_strlen($text, 'UTF-8') > self::MAX_BODY_PARAMETER_LENGTH
            || preg_match('/[\n\r\t]| {5}/', $text)
        ) {
            return null;
        }

        $returnToken = $this->linkToken($returnUrl, $config['return_url_prefix']);
        $unsubscribeToken = $this->linkToken($unsubscribeUrl, $config['unsubscribe_url_prefix']);
        if ($returnToken === null || $unsubscribeToken === null) {
            return null;
        }

        return [
            'name' => $config['campaign_template'],
            'language' => $language,
            'components' => [
                $this->body($text), $this->button('0', $returnToken), $this->button('1', $unsubscribeToken)
            ]
        ];
    }

    private static function validPrefix(mixed $prefix): bool
    {
        if (!is_string($prefix) || strlen($prefix) + self::LINK_TOKEN_LENGTH > self::MAX_BUTTON_URL_LENGTH
            || substr_count($prefix, '?') !== 1 || str_contains($prefix, '\\')
            || preg_match('/\?(?:___store=[a-zA-Z][a-zA-Z0-9_]*&)?token=\z/D', $prefix) !== 1
        ) {
            return false;
        }

        $url = $prefix . str_repeat('a', self::LINK_TOKEN_LENGTH);
        return Protocol::message('Link', $url, $url);
    }

    private function linkToken(#[\SensitiveParameter] string $url, string $prefix): ?string
    {
        if (!str_starts_with($url, $prefix)) {
            return null;
        }

        $token = substr($url, strlen($prefix));
        return preg_match('/\A[a-f0-9]{' . self::LINK_TOKEN_LENGTH . '}\z/D', $token) === 1 ? $token : null;
    }

    private function body(#[\SensitiveParameter] string $value): array
    {
        return ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $value]]];
    }

    private function button(string $index, #[\SensitiveParameter] string $value): array
    {
        return [
            'type' => 'button', 'sub_type' => 'url', 'index' => $index,
            'parameters' => [['type' => 'text', 'text' => $value]]
        ];
    }

    private function accepted(#[\SensitiveParameter] string $body): bool
    {
        $response = json_decode($body, true, 16);
        $message = $response['messages'][0] ?? null;
        $id = $message['id'] ?? null;
        return !isset($response['error']) && ($response['messaging_product'] ?? null) === 'whatsapp'
            && is_string($id) && preg_match('~\Awamid\.[A-Za-z0-9_+/=-]{1,1024}\z~D', $id) === 1
            && in_array($message['message_status'] ?? 'accepted', ['accepted', 'held_for_quality_assessment'], true);
    }
}
