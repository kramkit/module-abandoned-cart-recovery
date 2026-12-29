<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Cron\Channels;
use KramKit\AbandonedCartRecovery\Model\Campaign\DeliveryGuard;
use KramKit\AbandonedCartRecovery\Model\Channel\Direct\{Firebase, Sender, Twilio, WebPush, WhatsApp};
use KramKit\AbandonedCartRecovery\Model\Channel\{
    Accounting, Enrollment, Feedback, Gateway, OptionalModules, Protocol, Registry, Review, Settings, Transport, Worker
};
use Magento\Framework\App\{Area, Bootstrap, Config\ScopeConfigInterface, MutableScopeConfig, ResourceConnection, State};
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\{ScopeInterface, StoreManagerInterface};

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run only on a disposable Magento store with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_CRONTAB);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_CRONTAB));
$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$storeId = (int)$store->getId();
$registry = $om->get(Registry::class);
$db = $registry->db();
$customerTable = $om->get(ResourceConnection::class)->getTableName('customer_entity');
$tables = ['feedback', 'job', 'permission', 'block', 'quota'];
foreach ($tables as $name) {
    if ($db->fetchOne($db->select()->from($registry->table($name), 'COUNT(*)'))) {
        throw new RuntimeException('Use a disposable installation with empty channel subsystem tables.');
    }
}

$mutable = $om->get(MutableScopeConfig::class);
$set = static fn (string $path, string $value) => $mutable->setValue(
    'kramkit_cart_recovery/' . $path, $value, ScopeInterface::SCOPE_STORE, $storeId
);
$rate = static fn (int $value) => $mutable->setValue(
    'kramkit_cart_recovery/relay/per_minute', (string)$value, ScopeConfigInterface::SCOPE_TYPE_DEFAULT
);
$settings = new Settings($mutable);
$optional = $om->create(OptionalModules::class, ['settings' => $settings]);
$dependencies = ['settings' => $settings, 'optional' => $optional];
$gateway = $om->create(Gateway::class, $dependencies);
$enrollment = $om->create(Enrollment::class, $dependencies + ['gateway' => $gateway]);
$feedback = $om->create(Feedback::class, $dependencies);
$review = $om->get(Review::class);
$guard = new class extends DeliveryGuard {
    public string $result = 'allow';
    public array $accepted = [];
    public array $terminal = [];

    public function __construct()
    {
    }

    public function decision(int $storeId, int $customerId, string $deliveryKey): string
    {
        return $this->result;
    }

    public function submitted(int $storeId, int $customerId, string $deliveryKey): void
    {
        $this->accepted[$deliveryKey] = [$storeId, $customerId];
    }

    public function closed(int $storeId, int $customerId, string $deliveryKey, string $status): void
    {
        $this->terminal[$deliveryKey] = [$storeId, $customerId, $status];
    }
};
$relay = new class extends Transport {
    public array $calls = [];
    public array $next = [];
    public array $direct = [];
    public ?array $reply = null;

    public function request(string $url, array $headers, string $body): array
    {
        $this->direct[] = [$url, $body];
        $reply = $this->reply;
        $this->reply = null;
        [$status, $response] = $reply ?? match (parse_url($url, PHP_URL_HOST)) {
            'api.twilio.com' => [201, ['sid' => 'SM' . str_repeat('a', 32), 'status' => 'queued']],
            'graph.facebook.com' => [200, ['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.test']]]],
            'oauth2.googleapis.com' => [200, ['access_token' => 'fixture', 'token_type' => 'Bearer', 'expires_in' => 600]],
            'fcm.googleapis.com' => [200, ['name' => 'projects/fixture/messages/accepted']],
            'updates.push.services.mozilla.com' => [201, []],
            default => throw new RuntimeException('Unexpected direct provider.')
        };
        return ['status' => $status, 'body' => json_encode($response, JSON_THROW_ON_ERROR), 'retry_after' => '120'];
    }

    public function post(string $url, string $secret, string $id, string $body): array
    {
        $this->calls[] = ['id' => $id, 'data' => json_decode($body, true, 4, JSON_THROW_ON_ERROR)];
        $result = array_shift($this->next) ?? 202;
        if ($result === 0) {
            throw new RuntimeException('Injected ambiguous network result.');
        }
        return ['status' => $result, 'retry_after' => $result === 429 ? '120' : ''];
    }
};
$worker = $om->create(Worker::class, $dependencies + [
    'direct' => $om->create(Sender::class, [
        'twilio' => new Twilio($relay), 'whatsapp' => new WhatsApp($relay),
        'firebase' => new Firebase($relay), 'webpush' => new WebPush($relay)
    ]),
    'transport' => $relay, 'campaign' => $guard, 'gateway' => $gateway, 'enrollment' => $enrollment
]);
$cron = $om->create(Channels::class, [
    'worker' => $worker,
    'accounting' => $om->create(Accounting::class, ['campaign' => $guard])
]);
$destination = '+12025550115';
$email = 'channel-test-' . bin2hex(random_bytes(5)) . '@example.invalid';
$feedbackKey = str_repeat('f', 32);
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Failed channel check ' . $label);
    }
    ++$checks;
};
$event = static function (string $dispatch, string $status, string $id, int $age = 0) use ($feedback, $storeId, $feedbackKey): int {
    $timestamp = (string)(time() - $age);
    $body = json_encode(['store_id' => $storeId, 'dispatch_id' => $dispatch, 'event_id' => $id, 'status' => $status], JSON_THROW_ON_ERROR);
    return $feedback->receive($storeId, $timestamp, Protocol::sign('feedback', $feedbackKey, $timestamp, $body), $body);
};
$campaignId = static fn (string $key): string => hash('sha256', 'campaign:' . $key);
$customerId = 0;
try {
    $db->insert($customerTable, [
        'website_id' => (int)$store->getWebsiteId(), 'store_id' => $storeId, 'email' => $email,
        'firstname' => 'Renée', 'lastname' => 'Tanaka'
    ]);
    $customerId = (int)$db->lastInsertId($customerTable);
    $send = static fn (string $channel, string $key): string => $gateway->send(
        $storeId, $customerId, $channel, $key, 'Café — カート',
        'https://shop.example.invalid/cart?token=synthetic', 'https://shop.example.invalid/unsubscribe?token=synthetic'
    );
    $job = static fn (string $key): ?array => $registry->job($campaignId($key));
    $call = static fn (): array => $relay->calls[array_key_last($relay->calls)];
    $check($gateway->allows($storeId, $customerId, 'email') && !$gateway->allows($storeId, $customerId, 'sms'), 'default email and disabled SMS');
    $set('relay/external_email', '1');
    $check(!$gateway->allows($storeId, $customerId, 'email') && $gateway->emailAllowed($storeId, $email), 'external marketing ownership');
    $set('relay/external_email', '0');
    require __DIR__ . '/Support/DirectChannels.php';
    foreach ($tables as $name) {
        $db->delete($registry->table($name));
    }
    $guard->accepted = $guard->terminal = [];
    $set('relay/url', 'https://relay.example.invalid/recovery');
    $set('relay/secret', str_repeat('s', 32));
    $set('relay/feedback_secret', $feedbackKey);
    $rate(60);
    foreach (Settings::RELAYS as $channel) {
        $set('channel_' . $channel . '/owner', 'relay');
        $set('channel_' . $channel . '/daily_limit', '20');
        $set('channel_' . $channel . '/cost_units', '1');
        $set('channel_' . $channel . '/daily_budget', '20');
    }

    $set('relay/require_cookie_consent', '1');
    $check(!$enrollment->request($storeId, $customerId, 'sms', $destination), 'optional consent fails closed');
    $set('relay/require_cookie_consent', '0');
    $check($enrollment->request($storeId, $customerId, 'sms', $destination), 'separate SMS verification request');
    $check($send('sms', 'unverified') === 'suppressed', 'unverified destination unusable');
    $permission = $registry->permission($storeId, $customerId, 'sms');
    $verificationId = hash('sha256', 'verification:' . $permission['revision']);
    $verification = $registry->job($verificationId);
    $check($permission['endpoint'] !== $destination && !str_contains($verification['payload'], $destination),
        'encrypted private state');
    $cron->execute();
    $smsChallenge = $call();
    $check($smsChallenge['data']['purpose'] === 'verification' && $smsChallenge['data']['destination'] === $destination,
        'relay sends possession code only to nominated destination');
    $check($registry->job($verificationId)['payload'] === null, 'challenge erased after handoff');
    $code = $smsChallenge['data']['code'];
    $check(!$enrollment->confirm($storeId, $customerId, 'whatsapp', $code), 'code channel scope');
    $check(!$enrollment->confirm($storeId, $customerId + 1, 'sms', $code), 'code account scope');
    $check($enrollment->confirm($storeId, $customerId, 'sms', $code)
        && !$enrollment->confirm($storeId, $customerId, 'sms', $code), 'one-time verification');
    $check($gateway->allows($storeId, $customerId, 'sms') && !$gateway->allows($storeId, $customerId, 'whatsapp'),
        'permissions remain independent');

    $columns = $db->describeTable($registry->table('job'));
    $whitelist = json_decode(file_get_contents(dirname(__DIR__, 2) . '/etc/db_schema_whitelist.json'), true, 16, JSON_THROW_ON_ERROR);
    $check(($columns['provider']['DEFAULT'] ?? null) === 'relay' && !$columns['provider']['NULLABLE']
        && ($whitelist['kramkit_recovery_channel_job']['column']['provider'] ?? false),
        'existing jobs inherit the relay provider on upgrade');
    $check($send('sms', 'switch') === 'submitted' && $job('switch')['provider'] === 'relay', 'original route recorded');
    $directCount = count($relay->direct);
    $set('channel_sms/account_sid', 'AC' . str_repeat('e', 32));
    $set('channel_sms/auth_token', 'fixture');
    $set('channel_sms/from', '+12025550101');
    $set('channel_sms/owner', 'twilio');
    $check($settings->route($storeId, 'sms')['provider'] === 'twilio' && !$gateway->allows($storeId, $customerId, 'sms'),
        'a valid direct route requires separate verification');
    $cron->execute();
    $check($job('switch')['status'] === 'suppressed' && $job('switch')['payload'] === null
        && count($relay->calls) === 1 && count($relay->direct) === $directCount, 'no forwarding after a route switch');
    $set('channel_sms/owner', 'relay');
    $check($gateway->allows($storeId, $customerId, 'sms') && $send('sms', 'switch') === 'suppressed',
        'restoring the verified relay never revives a closed job');

    $rate(1);
    $check($send('sms', 'first') === 'submitted' && $send('sms', 'first') === 'submitted', 'idempotent campaign outbox');
    $check(!str_contains($job('first')['payload'], 'synthetic'), 'protected message and links at rest');
    $cron->execute();
    $check(count($relay->calls) === 1 && $job('first')['reason'] === 'quota_wait', 'shared rolling provider limit');
    $rate(60);
    $db->update($registry->table('job'), ['due_at' => time()], ['dispatch_id = ?' => $campaignId('first')]);
    $relay->next = [429, 202];
    $cron->execute();
    $rateLimited = $call();
    $check($job('first')['due_at'] >= time() + 118 && $job('first')['status'] === 'queued' && count($relay->calls) === 2,
        '429 is parked using Retry-After');
    $cron->execute();
    $check(count($relay->calls) === 2, 'provider cooldown suppresses early retry');
    $db->update($registry->table('quota'), ['until_at' => 0], ['window_at = ?' => 0]);
    $db->update($registry->table('job'), ['due_at' => time()], ['dispatch_id = ?' => $campaignId('first')]);
    $cron->execute();
    $check($rateLimited === $call() && $job('first')['status'] === 'submitted' && $job('first')['payload'] === null,
        'safe retry uses same ID and payload then purges message');
    $check($guard->accepted === ['first' => [$storeId, $customerId]], 'provider acceptance recorded once');
    $check($event($campaignId('first'), 'delivered', 'feedback-1', 301) === 401, 'stale message rejected');
    $check($event($campaignId('first'), 'delivered', 'feedback-1') === 204
        && $event($campaignId('first'), 'delivered', 'feedback-1') === 204
        && $event($campaignId('first'), 'failed', 'feedback-1') === 409, 'signed feedback dedup');
    $check($job('first')['status'] === 'delivered', 'signed delivery confirmation');

    $set('channel_sms/daily_budget', '3');
    $check($send('sms', 'budget') === 'submitted', 'cost-bound job queued');
    $cron->execute();
    $check($job('budget')['reason'] === 'quota_wait' && count($relay->calls) === 3, 'store channel budget enforced');
    $set('channel_sms/daily_budget', '20');

    $check($enrollment->request($storeId, $customerId, 'push', 'demo:synthetic-device-identifier'), 'push verification');
    $cron->execute();
    $check($enrollment->confirm($storeId, $customerId, 'push', $call()['data']['code']), 'push possession confirmed');
    $guard->result = 'suppress';
    $check($send('push', 'paused') === 'submitted', 'campaign job queued before pause');
    $cron->execute();
    $check($job('paused')['status'] === 'suppressed' && count($relay->calls) === 4
        && ($guard->terminal['paused'][2] ?? null) === 'suppressed', 'guard rechecked before provider call');
    $guard->result = 'allow';

    $check($send('push', 'uncertain') === 'submitted', 'second campaign queued');
    $relay->next = [0];
    $cron->execute();
    $cron->execute();
    $check($job('uncertain')['status'] === 'unknown' && count($relay->calls) === 5, 'ambiguous send never repeated');
    $check($review->rows($storeId, false)[0]['dispatch_id'] === $campaignId('uncertain')
        && !$review->acknowledge($storeId + 1, $campaignId('uncertain'))
        && $review->acknowledge($storeId, $campaignId('uncertain'))
        && count($review->rows($storeId, true)) === 1, 'dead-letter review store scope');

    $check($event($campaignId('first'), 'opt_out', 'feedback-2') === 204
        && !$gateway->allows($storeId, $customerId, 'sms')
        && $gateway->allows($storeId, $customerId, 'push'), 'provider opt-out scoped to its channel');
    $check($event($campaignId('uncertain'), 'hard_bounce', 'feedback-3') === 204
        && !$gateway->allows($storeId, $customerId, 'push'), 'signed hard bounce suppression');
    $gateway->blockEmail($email, 'hard_bounce');
    $check(!$gateway->allows($storeId, $customerId, 'email') && !$gateway->emailAllowed($storeId, $email), 'native email bounce suppression');
    $gateway->suppress($customerId);
    $check(!$enrollment->request($storeId, $customerId, 'whatsapp', '+447700900222'), 'permanent cross-channel unsubscribe');
    echo 'Channel integration checks passed (' . $checks . ").\n";
} finally {
    foreach ($tables as $name) {
        $db->delete($registry->table($name));
    }
    if ($customerId) {
        $db->delete($customerTable, ['entity_id = ?' => $customerId]);
    }
}
