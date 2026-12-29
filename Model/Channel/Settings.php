<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel;

use KramKit\AbandonedCartRecovery\Model\Channel\Direct\{Firebase, Twilio, WebPush, WhatsApp};
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Settings
{
    public const OPTIONS = ['email', 'sms', 'whatsapp', 'push'];
    public const RELAYS = ['sms', 'whatsapp', 'push'];
    private const ROOT = 'kramkit_cart_recovery/';
    private const PROVIDERS = [
        'sms' => ['twilio', 'relay'],
        'whatsapp' => ['whatsapp', 'relay'],
        'push' => ['firebase', 'webpush', 'relay']
    ];
    private const FIELDS = [
        'twilio' => ['account_sid', 'auth_token', 'from'],
        'whatsapp' => [
            'phone_number_id', 'access_token', 'api_version', 'language', 'verification_template',
            'campaign_template', 'return_url_prefix', 'unsubscribe_url_prefix'
        ],
        'firebase' => ['project_id', 'client_email', 'private_key'],
        'webpush' => ['subject']
    ];

    public function __construct(private readonly ScopeConfigInterface $scope)
    {
    }

    public function owns(int $store, string $channel): bool
    {
        return $channel === 'email'
            ? $this->read($store, 'relay/external_email') !== '1'
            : $this->route($store, $channel) !== null;
    }

    public function requiresCookieConsent(int $store): bool
    {
        return $this->read($store, 'relay/require_cookie_consent') === '1';
    }

    public function webhookTelemetry(int $store): bool
    {
        return $this->read($store, 'relay/webhook_telemetry') === '1';
    }

    /** Resolve credentials only for the selected provider. Never fall back to another route. */
    public function route(int $store, string $channel): ?array
    {
        if (!isset(self::PROVIDERS[$channel])) {
            return null;
        }
        $group = 'channel_' . $channel . '/';
        $provider = $this->read($store, $group . 'owner');
        if (!in_array($provider, self::PROVIDERS[$channel], true)) {
            return null;
        }
        $rate = $this->number(0, 'relay/per_minute', 1, 6000);
        $daily = $this->number($store, $group . 'daily_limit', 1, 100000);
        $cost = $this->number($store, $group . 'cost_units', 0, 1000000);
        $budget = $this->number($store, $group . 'daily_budget', 0, 1000000000);
        if ($rate === null || $daily === null || $budget === null || $cost === null || $cost > $budget) {
            return null;
        }
        $route = compact('provider', 'rate', 'daily', 'cost', 'budget');
        if ($provider === 'relay') {
            $endpoint = $this->read($store, 'relay/url');
            $key = $this->secret($store, 'relay/secret');
            if (!Protocol::isRelayUrl($endpoint) || $key === '' || !($feedback = $this->feedbackSecret($store))
                || hash_equals($key, $feedback)
            ) {
                return null;
            }
            return $route + [
                'endpoint' => $endpoint, 'secret' => $key, 'route_key' => hash('sha256', $endpoint),
                'quota_key' => (string)parse_url($endpoint, PHP_URL_HOST)
            ];
        }

        $config = [];
        foreach (self::FIELDS[$provider] as $field) {
            $config[$field] = $this->read($store, $group . $field);
        }
        if ($provider === 'webpush') {
            $keys = json_decode($this->read($store, $group . 'vapid_keys'), true, 3);
            if (!is_string($keys['public_key'] ?? null) || !is_string($keys['private_key'] ?? null)) {
                return null;
            }
            $config['public_key'] = $keys['public_key'];
            $config['private_key'] = $keys['private_key'];
        }
        // Consent follows the sender identity, not a renewable API credential.
        $identity = match ($provider) {
            'twilio' => Twilio::valid($config) ? [$config['account_sid'], $config['from']] : null,
            'whatsapp' => WhatsApp::valid($config) ? [$config['phone_number_id']] : null,
            'firebase' => Firebase::valid($config) ? [$config['project_id']] : null,
            'webpush' => WebPush::valid($config) ? [$config['public_key']] : null
        };
        if (!$identity) {
            return null;
        }
        return $route + [
            'config' => $config,
            'route_key' => hash('sha256', json_encode([$provider, $identity], JSON_THROW_ON_ERROR)),
            'quota_key' => $provider . ':' . $identity[0]
        ];
    }

    public function feedbackSecret(int $store): string
    {
        return $this->secret($store, 'relay/feedback_secret');
    }

    private function secret(int $store, string $path): string
    {
        $secret = $this->read($store, $path);
        return preg_match('/\A[!-~]{32,256}\z/D', $secret) ? $secret : '';
    }

    private function number(int $store, string $path, int $min, int $max): ?int
    {
        $value = filter_var($this->read($store, $path), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max]
        ]);
        return $value === false ? null : $value;
    }

    private function read(int $store, string $path): string
    {
        return trim((string)$this->scope->getValue(
            self::ROOT . $path,
            $store > 0 ? ScopeInterface::SCOPE_STORE : ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            $store > 0 ? $store : ''
        ));
    }
}
