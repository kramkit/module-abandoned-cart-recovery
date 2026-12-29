<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel\Direct;

use KramKit\AbandonedCartRecovery\Model\Channel\Protocol;
use KramKit\AbandonedCartRecovery\Model\Channel\Transport;

class Twilio
{
    private const MAX_BODY_LENGTH = 1600;
    private const REJECTION_CODES = [21606, 21608];

    public function __construct(private readonly Transport $transport)
    {
    }

    public static function valid(#[\SensitiveParameter] array $config): bool
    {
        return is_string($config['account_sid'] ?? null)
            && preg_match('/\AAC[0-9a-fA-F]{32}\z/D', $config['account_sid']) === 1
            && is_string($config['auth_token'] ?? null)
            && preg_match('/\A[!-~]{1,256}\z/D', $config['auth_token']) === 1
            && is_string($config['from'] ?? null)
            && Protocol::endpoint('sms', $config['from']) === $config['from'];
    }

    /** @return array{status:int, retry_after:string, opt_out?:bool, error_code?:int} */
    public function send(#[\SensitiveParameter] array $config, #[\SensitiveParameter] array $payload): array
    {
        $destination = $payload['destination'] ?? null;
        $message = $this->message($payload);
        if (!self::valid($config) || !is_string($destination) || Protocol::endpoint('sms', $destination) !== $destination
            || $message === null || !mb_check_encoding($message, 'UTF-8')
            || strlen(mb_convert_encoding($message, 'UTF-16BE', 'UTF-8')) > 2 * self::MAX_BODY_LENGTH
        ) {
            return ['status' => 400, 'retry_after' => ''];
        }

        $response = $this->transport->request(
            'https://api.twilio.com/2010-04-01/Accounts/' . $config['account_sid'] . '/Messages.json',
            [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
                'Authorization: Basic ' . base64_encode($config['account_sid'] . ':' . $config['auth_token'])
            ],
            http_build_query(['To' => $destination, 'From' => $config['from'], 'Body' => $message], '', '&')
        );
        $status = $response['status'];
        $rejected = in_array($status, [400, 403], true);
        $result = $rejected || $status === 201 ? json_decode($response['body'], true, 8) : null;
        $code = $rejected ? ($result['code'] ?? null) : null;
        if ($status === 400 && $code === 21610) {
            return ['status' => 403, 'retry_after' => '', 'opt_out' => true];
        }
        if (in_array($code, self::REJECTION_CODES, true)) {
            return ['status' => $status, 'retry_after' => '', 'error_code' => $code];
        }
        if ($status >= 200 && $status < 300 && ($status !== 201 || !$this->accepted($result))) {
            $status = 0;
        }

        return ['status' => $status, 'retry_after' => $status === 429 ? $response['retry_after'] : ''];
    }

    private function message(#[\SensitiveParameter] array $payload): ?string
    {
        if (($payload['purpose'] ?? '') === 'verification') {
            $code = $payload['code'] ?? null;
            $sender = $payload['sender_name'] ?? null;
            if (!is_string($code) || preg_match('/\A[A-F0-9]{10}\z/D', $code) !== 1
                || !is_string($sender) || trim($sender) === '' || preg_match('/[\x00-\x1F\x7F]/', $sender)
            ) {
                return null;
            }

            return __('Your cart recovery verification code for %1 is %2.', $sender, $code)
                . "\n" . __('Reply %1 to unsubscribe.', 'STOP');
        }

        $text = $payload['text'] ?? null;
        $returnUrl = $payload['return_url'] ?? null;
        $unsubscribeUrl = $payload['unsubscribe_url'] ?? null;
        if (($payload['purpose'] ?? '') !== 'campaign' || !is_string($text)
            || !is_string($returnUrl) || !is_string($unsubscribeUrl)
            || !Protocol::message($text, $returnUrl, $unsubscribeUrl)
        ) {
            return null;
        }

        return $text . "\n" . $returnUrl . "\n" . __('Stop cart reminders: %1', $unsubscribeUrl)
            . "\n" . __('Reply %1 to unsubscribe.', 'STOP');
    }

    private function accepted(#[\SensitiveParameter] mixed $message): bool
    {
        $sid = $message['sid'] ?? null;
        return is_string($sid) && preg_match('/\A(?:SM|MM)[0-9a-fA-F]{32}\z/D', $sid) === 1
            && !isset($message['error_code']) && !isset($message['code'])
            && in_array($message['status'] ?? null, ['accepted', 'queued', 'sending', 'sent', 'delivered'], true);
    }
}
