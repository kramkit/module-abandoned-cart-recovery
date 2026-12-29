<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Model\Campaign\Mailer;
use KramKit\AbandonedCartRecovery\Model\Channel\Direct\WebPush;
use Magento\Framework\Encryption\EncryptorInterface;

// Runs in the Channels fixture with a real Magento queue and an in-memory HTTP transport.
if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable' || !isset($relay, $guard, $check)) {
    throw new RuntimeException('Use the Channels integration test.');
}
$initialChecks = $checks;
$links = $om->get(Mailer::class)->links($storeId, str_repeat('a', 64), str_repeat('b', 64));
$directSend = static fn (string $channel, string $key): string => $gateway->send(
    $storeId, $customerId, $channel, $key, 'Café — カート', $links['cart_url'], $links['unsubscribe_url']
);
$keys = WebPush::generateKeys();
$browser = json_encode([
    'endpoint' => 'https://updates.push.services.mozilla.com/wpush/v2/test',
    'keys' => ['p256dh' => WebPush::generateKeys()['public_key'], 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]
], JSON_THROW_ON_ERROR);
openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
$configurations = [
    'twilio' => ['sms', '+12025550113', [
        'account_sid' => 'AC' . str_repeat('b', 32), 'auth_token' => 'fixture', 'from' => '+12025550101'
    ]],
    'whatsapp' => ['whatsapp', '+12025550114', [
        'phone_number_id' => '123456789', 'access_token' => 'fixture', 'api_version' => 'v23.0',
        'language' => 'en_US', 'verification_template' => 'cart_verify', 'campaign_template' => 'cart_recover',
        'return_url_prefix' => substr($links['cart_url'], 0, -128),
        'unsubscribe_url_prefix' => substr($links['unsubscribe_url'], 0, -128)
    ]],
    'firebase' => ['push', str_repeat('device', 130), [
        'project_id' => 'fixture', 'client_email' => 'push@fixture.iam.gserviceaccount.com',
        'private_key' => str_replace("\n", '\n', $pem)
    ]],
    'webpush' => ['push', $browser, ['subject' => 'mailto:push@example.invalid', 'vapid_keys' => json_encode($keys)]]
];
$rate(60);
foreach ($configurations as $provider => [$channel, $address, $fields]) {
    // Each provider gets an independent attempt budget.
    $db->delete($registry->table('quota'));
    $path = 'channel_' . $channel . '/';
    foreach (['owner' => $provider] + $fields as $field => $value) {
        $set($path . $field, $value);
    }
    $check($settings->route($storeId, $channel)['provider'] === $provider, $provider . ' route without relay credentials');
    $check(!$gateway->allows($storeId, $customerId, $channel), $provider . ' fresh consent required');
    $check($enrollment->request($storeId, $customerId, $channel, $address), $provider . ' enrollment');
    $permission = $registry->permission($storeId, $customerId, $channel);
    $id = hash('sha256', 'verification:' . $permission['revision']);
    $encrypted = $registry->job($id)['payload'];
    $challenge = json_decode($om->get(EncryptorInterface::class)->decrypt($encrypted), true, 4, JSON_THROW_ON_ERROR)['code'];
    $check(!$enrollment->confirm($storeId, $customerId, $channel, $challenge), $provider . ' cannot confirm an unsent code');
    $cron->execute();
    $check($registry->job($id)['status'] === 'submitted' && $registry->job($id)['payload'] === null
        && $registry->job($id)['provider'] === $provider, $provider . ' code handoff and erasure');
    $check($enrollment->confirm($storeId, $customerId, $channel, $challenge), $provider . ' verified possession');
    $check($directSend($channel, $provider) === 'submitted', $provider . ' queue');
    $cron->execute();
    $check($job($provider)['status'] === 'submitted' && isset($guard->accepted[$provider])
        && $job($provider)['accounting'] === 'counted', $provider . ' campaign accepted once');
    $set('relay/feedback_secret', $feedbackKey);
    $check($event($campaignId($provider), 'opt_out', 'event-' . $provider) === 404,
        $provider . ' isolated from relay feedback');
    $set('relay/feedback_secret', '');
    $check($gateway->allows($storeId, $customerId, $channel), $provider . ' still active');

    [$status, $body, $reason] = match ($provider) {
        'twilio' => [400, ['code' => 21608], 'twilio_recipient'],
        'whatsapp' => [400, ['error' => ['code' => 132001]], 'whatsapp_template'],
        'firebase' => [403, [], 'provider_access'],
        'webpush' => [413, [], 'provider_size']
    };
    $key = 'rejected-' . $provider;
    $directSend($channel, $key);
    $relay->reply = [$status, $body + ['message' => 'private diagnostic']];
    $cron->execute();
    $failed = $job($key);
    $check($failed['status'] === 'dead' && $failed['reason'] === $reason && $failed['payload'] === null
        && !str_contains(json_encode($review->rows($storeId, false)), 'private diagnostic')
        && $gateway->allows($storeId, $customerId, $channel), $provider . ' redacted failure preserves permission');

    if ($provider === 'twilio') {
        $set($path . 'auth_token', 'rotated');
        $check($gateway->allows($storeId, $customerId, 'sms'), 'token rotation preserves sender');
        $directSend('sms', 'changed');
        $set($path . 'from', '+12025550102');
        $before = count($relay->direct);
        $cron->execute();
        $check($job('changed')['status'] === 'suppressed' && count($relay->direct) === $before, 'changed sender stops queued contact');
        $set($path . 'from', $fields['from']);
        $directSend('sms', 'stop');
        $relay->reply = [400, ['code' => 21610]];
        $cron->execute();
        $check($job('stop')['status'] === 'opted_out' && !$gateway->allows($storeId, $customerId, 'sms')
            && !$enrollment->request($storeId, $customerId, 'sms', $address), 'Twilio STOP blocks this destination');
    } elseif ($provider === 'whatsapp') {
        $directSend($channel, 'throttle');
        $relay->reply = [429, []];
        $cron->execute();
        $check($job('throttle')['status'] === 'queued' && $job('throttle')['due_at'] > time() + 110, 'direct provider retry delay');
        $enrollment->revoke($storeId, $customerId, $channel);
        $check($job('throttle')['status'] === 'suppressed', 'revocation cancels delayed retries');
    } elseif ($provider === 'firebase') {
        $directSend($channel, 'unclear');
        $relay->reply = [503, []];
        $cron->execute();
        $before = count($relay->direct);
        $cron->execute();
        $check($job('unclear')['status'] === 'unknown' && count($relay->direct) === $before, 'ambiguous direct submission is never replayed');
    } else {
        $directSend($channel, 'expired-browser');
        $relay->reply = [410, []];
        $cron->execute();
        $check($job('expired-browser')['reason'] === 'subscription_expired'
            && !$registry->permission($storeId, $customerId, $channel), 'expired subscription retired');
    }
}
$check(!$relay->calls && count($relay->direct) === 17, 'four native integrations make no relay calls');
echo 'Direct channel checks passed (' . ($checks - $initialChecks) . ").\n";
$checks = $initialChecks;
