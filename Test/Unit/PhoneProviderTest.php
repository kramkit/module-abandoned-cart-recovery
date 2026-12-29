<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Test\Unit;

use KramKit\AbandonedCartRecovery\Model\Channel\Direct\Twilio;
use KramKit\AbandonedCartRecovery\Model\Channel\Direct\WhatsApp;
use KramKit\AbandonedCartRecovery\Model\Channel\Transport;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Model/Channel/Protocol.php';
require_once dirname(__DIR__, 2) . '/Model/Channel/Transport.php';
require_once dirname(__DIR__, 2) . '/Model/Channel/Direct/Twilio.php';
require_once dirname(__DIR__, 2) . '/Model/Channel/Direct/WhatsApp.php';

final class PhoneProviderTest extends TestCase
{
    private const WHATSAPP = [
        'phone_number_id' => '123456789012345',
        'access_token' => 'synthetic_whatsapp_token',
        'api_version' => 'v26.0',
        'language' => 'en_US',
        'verification_template' => 'cart_verification',
        'campaign_template' => 'cart_reminders',
        'return_url_prefix' => 'https://shop.example/cartrecovery/campaign/resume/?___store=en&token=',
        'unsubscribe_url_prefix' => 'https://shop.example/cartrecovery/campaign/unsubscribe/?___store=en&token='
    ];
    private const VERIFICATION = [
        'destination' => '+15550102020', 'purpose' => 'verification', 'code' => '1AB234CD56',
        'sender_name' => 'Café カート'
    ];

    private static function twilio(): array
    {
        return [
            'account_sid' => sprintf('AC%032x', 42),
            'auth_token' => 'synthetic-twilio-token',
            'from' => '+15550101010'
        ];
    }

    public function testOnlyWellFormedProviderSettingsAreAccepted(): void
    {
        self::assertTrue(Twilio::valid(self::twilio()));
        self::assertTrue(WhatsApp::valid(self::WHATSAPP));

        foreach ([
            'account_sid' => 'AC0123/../../Messages.json',
            'auth_token' => "example\r\nMalformed: Yes",
            'from' => '15550101010'
        ] as $key => $value) {
            self::assertFalse(Twilio::valid(array_replace(self::twilio(), [$key => $value])));
        }
        foreach ([
            'phone_number_id' => '123/another/path',
            'access_token' => "example\r\nMalformed: Yes",
            'api_version' => '//example.invalid/messages',
            'verification_template' => 'Cart verification',
            'campaign_template' => self::WHATSAPP['verification_template'],
            'return_url_prefix' => 'https://user@shop.example/resume/?token=',
            'unsubscribe_url_prefix' => 'https://shop.example/unsubscribe/?token={{1}}'
        ] as $key => $value) {
            self::assertFalse(WhatsApp::valid(array_replace(self::WHATSAPP, [$key => $value])));
        }
    }

    public function testTwilioPostsVerificationAndCampaignBodies(): void
    {
        $transport = $this->createMock(Transport::class);
        $campaign = $this->campaign();
        $expectedMessages = [
            'Your cart recovery verification code for Café カート is ' . self::VERIFICATION['code']
                . ".\nReply STOP to unsubscribe.",
            $campaign['text'] . "\n" . $campaign['return_url'] . "\nStop cart reminders: " . $campaign['unsubscribe_url']
                . "\nReply STOP to unsubscribe."
        ];
        $transport->expects(self::exactly(2))->method('request')->willReturnCallback(
            static function (string $url, array $headers, string $body) use (&$expectedMessages): array {
                self::assertSame(
                    'https://api.twilio.com/2010-04-01/Accounts/' . self::twilio()['account_sid'] . '/Messages.json',
                    $url
                );
                self::assertContains('Content-Type: application/x-www-form-urlencoded', $headers);
                self::assertContains('Authorization: Basic ' . base64_encode(
                    self::twilio()['account_sid'] . ':' . self::twilio()['auth_token']
                ), $headers);
                parse_str($body, $fields);
                self::assertSame([
                    'To' => self::VERIFICATION['destination'], 'From' => self::twilio()['from'],
                    'Body' => array_shift($expectedMessages)
                ], $fields);
                return [
                    'status' => 201, 'retry_after' => '',
                    'body' => json_encode([
                        'sid' => 'SM' . str_repeat('a', 32), 'status' => 'queued', 'error_code' => null,
                        'body' => $fields['Body'], 'to' => $fields['To']
                    ], JSON_THROW_ON_ERROR)
                ];
            }
        );

        $provider = new Twilio($transport);
        self::assertSame(['status' => 201, 'retry_after' => ''], $provider->send(self::twilio(), self::VERIFICATION));
        self::assertSame(['status' => 201, 'retry_after' => ''], $provider->send(self::twilio(), $campaign));
    }

    public function testWhatsAppPostsCopyCodeAndTheTwoCampaignButtonSuffixes(): void
    {
        $transport = $this->createMock(Transport::class);
        $campaign = $this->campaign();
        $expectedTemplates = [
            [
                'name' => self::WHATSAPP['verification_template'], 'language' => ['code' => 'en_US'],
                'components' => [
                    ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => self::VERIFICATION['code']]]],
                    [
                        'type' => 'button', 'sub_type' => 'url', 'index' => '0',
                        'parameters' => [['type' => 'text', 'text' => self::VERIFICATION['code']]]
                    ]
                ]
            ],
            [
                'name' => self::WHATSAPP['campaign_template'], 'language' => ['code' => 'en_US'],
                'components' => [
                    ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $campaign['text']]]],
                    [
                        'type' => 'button', 'sub_type' => 'url', 'index' => '0',
                        'parameters' => [['type' => 'text', 'text' => str_repeat('a', 128)]]
                    ],
                    [
                        'type' => 'button', 'sub_type' => 'url', 'index' => '1',
                        'parameters' => [['type' => 'text', 'text' => str_repeat('b', 128)]]
                    ]
                ]
            ]
        ];
        $transport->expects(self::exactly(2))->method('request')->willReturnCallback(
            static function (string $url, array $headers, string $body) use (&$expectedTemplates): array {
                self::assertSame('https://graph.facebook.com/v26.0/123456789012345/messages', $url);
                self::assertContains('Content-Type: application/json', $headers);
                self::assertContains('Authorization: Bearer ' . self::WHATSAPP['access_token'], $headers);
                self::assertSame([
                    'messaging_product' => 'whatsapp', 'recipient_type' => 'individual',
                    'to' => '15550102020', 'type' => 'template', 'template' => array_shift($expectedTemplates)
                ], json_decode($body, true, 16, JSON_THROW_ON_ERROR));
                return [
                    'status' => 200, 'retry_after' => '',
                    'body' => '{"messaging_product":"whatsapp","messages":[{"id":"wamid.HBgL="}]}'
                ];
            }
        );

        $provider = new WhatsApp($transport);
        self::assertSame(['status' => 200, 'retry_after' => ''], $provider->send(self::WHATSAPP, self::VERIFICATION));
        self::assertSame(['status' => 200, 'retry_after' => ''], $provider->send(self::WHATSAPP, $campaign));
    }

    public function testInvalidPhoneMessagesNeverContactTheProvider(): void
    {
        $transport = $this->createMock(Transport::class);
        $transport->expects(self::never())->method('request');
        $campaign = $this->campaign();
        $twilio = new Twilio($transport);
        $whatsApp = new WhatsApp($transport);
        $rejected = ['status' => 400, 'retry_after' => ''];

        self::assertSame($rejected, $twilio->send(self::twilio(), array_replace(self::VERIFICATION, ['code' => '123'])));
        self::assertSame($rejected, $twilio->send(self::twilio(), array_replace(self::VERIFICATION, ['sender_name' => ''])));
        self::assertSame($rejected, $twilio->send(self::twilio(), array_replace($campaign, ['text' => str_repeat('x', 1600)])));
        foreach ([
            ['destination' => '15550102020'],
            ['text' => str_repeat('x', 901)],
            ['text' => "Café\nSaved cart"],
            ['return_url' => str_replace('shop.example', 'other.example', $campaign['return_url'])],
            ['return_url' => str_replace('___store=en', '___store=fr', $campaign['return_url'])],
            ['unsubscribe_url' => $campaign['unsubscribe_url'] . '&other=parameter']
        ] as $invalidFields) {
            self::assertSame($rejected, $whatsApp->send(self::WHATSAPP, array_replace($campaign, $invalidFields)));
        }
    }

    public function testUnconfirmedResponsesStayAmbiguousAndRateLimitsKeepRetryAfter(): void
    {
        $transport = $this->createMock(Transport::class);
        $transport->expects(self::exactly(7))->method('request')->willReturn(
            ['status' => 201, 'retry_after' => '', 'body' => '<html>Unexpected success page</html>'],
            ['status' => 201, 'retry_after' => '', 'body' => '{"sid":"SM' . str_repeat('a', 32) . '","status":"failed"}'],
            ['status' => 429, 'retry_after' => '180', 'body' => '{"code":21608,"message":"private diagnostic"}'],
            ['status' => 200, 'retry_after' => '', 'body' => '{"messaging_product":"whatsapp","messages":[]}'],
            ['status' => 200, 'retry_after' => '', 'body' => '{"messaging_product":"whatsapp","messages":[{"id":"wamid.HBgL=","message_status":"held_for_quality_assessment"}]}'],
            ['status' => 429, 'retry_after' => '180', 'body' => '{"error":{"code":131030}}'],
            ['status' => 401, 'retry_after' => '', 'body' => '{"error":{"message":"private diagnostic"}}']
        );
        $twilio = new Twilio($transport);
        $whatsApp = new WhatsApp($transport);
        $ambiguous = ['status' => 0, 'retry_after' => ''];
        $limited = ['status' => 429, 'retry_after' => '180'];

        self::assertSame($ambiguous, $twilio->send(self::twilio(), self::VERIFICATION));
        self::assertSame($ambiguous, $twilio->send(self::twilio(), self::VERIFICATION));
        self::assertSame($limited, $twilio->send(self::twilio(), self::VERIFICATION));
        self::assertSame($ambiguous, $whatsApp->send(self::WHATSAPP, self::VERIFICATION));
        self::assertSame(['status' => 200, 'retry_after' => ''], $whatsApp->send(self::WHATSAPP, $this->campaign()));
        self::assertSame($limited, $whatsApp->send(self::WHATSAPP, self::VERIFICATION));
        self::assertSame(['status' => 401, 'retry_after' => ''], $whatsApp->send(self::WHATSAPP, self::VERIFICATION));
    }

    public function testTwilioRejectionsReturnOnlyAllowlistedIntegerCodes(): void
    {
        foreach ([400 => 21606, 403 => 21608] as $status => $code) {
            $transport = $this->createMock(Transport::class);
            $transport->expects(self::once())->method('request')->willReturn([
                'status' => $status, 'retry_after' => '180',
                'body' => json_encode([
                    'code' => $code, 'status' => $status,
                    'message' => 'Could not send to ' . self::VERIFICATION['destination'],
                    'account_sid' => self::twilio()['account_sid'], 'sid' => 'SM' . str_repeat('a', 32)
                ], JSON_THROW_ON_ERROR)
            ]);
            self::assertSame(
                ['status' => $status, 'retry_after' => '', 'error_code' => $code],
                (new Twilio($transport))->send(self::twilio(), self::VERIFICATION)
            );
        }
    }

    public function testWhatsAppRejectionsReturnOnlyAllowlistedIntegerCodes(): void
    {
        foreach ([[400, 131030], [403, 132000], [400, 132001], [400, 132012]] as [$status, $code]) {
            $transport = $this->createMock(Transport::class);
            $transport->expects(self::once())->method('request')->willReturn([
                'status' => $status, 'retry_after' => '180',
                'body' => json_encode(['error' => [
                    'code' => $code, 'fbtrace_id' => 'synthetic-trace-id',
                    'message' => 'Could not send to ' . self::VERIFICATION['destination'],
                    'error_data' => ['details' => 'Account ' . self::WHATSAPP['phone_number_id']]
                ]], JSON_THROW_ON_ERROR)
            ]);
            self::assertSame(
                ['status' => $status, 'retry_after' => '', 'error_code' => $code],
                (new WhatsApp($transport))->send(self::WHATSAPP, self::VERIFICATION)
            );
        }
    }

    public function testMalformedUnrecognizedAndAmbiguousResponsesReturnNoErrorCode(): void
    {
        $testCases = [
            Twilio::class => [
                'malformed JSON' => [400, '{"code":21608', 400],
                'string code' => [400, '{"code":"21608"}', 400],
                'nested code' => [400, '{"error":{"code":21608}}', 400],
                'unexpected success' => [201, '{"code":21608}', 0],
                'unavailable' => [503, '{"code":21608}', 503]
            ],
            WhatsApp::class => [
                'malformed JSON' => [403, '{"error":{"code":131030}', 403],
                'string code' => [400, '{"error":{"code":"131030"}}', 400],
                'float code' => [400, '{"error":{"code":131030.0}}', 400],
                'unrecognized code' => [400, '{"error":{"code":131031,"error_subcode":131030}}', 400],
                'scalar error' => [400, '{"error":"131030"}', 400],
                'top-level code' => [400, '{"code":131030}', 400],
                'unexpected success' => [200, '{"error":{"code":131030}}', 0],
                'transient error' => [400, '{"error":{"code":131030,"is_transient":true}}', 400],
                'unavailable' => [503, '{"error":{"code":131030}}', 503]
            ]
        ];
        foreach ($testCases as $providerClass => $cases) {
            $config = $providerClass === Twilio::class ? self::twilio() : self::WHATSAPP;
            foreach ($cases as $case => [$status, $body, $expectedStatus]) {
                $transport = $this->createMock(Transport::class);
                $transport->expects(self::once())->method('request')->willReturn([
                    'status' => $status, 'retry_after' => '180', 'body' => $body
                ]);
                self::assertSame(
                    ['status' => $expectedStatus, 'retry_after' => ''],
                    (new $providerClass($transport))->send($config, self::VERIFICATION),
                    $providerClass . ' ' . $case
                );
            }
        }
    }

    public function testOnlyTwilioStopRejectionMarksTheRecipientAsOptedOut(): void
    {
        $transport = $this->createMock(Transport::class);
        $transport->expects(self::exactly(3))->method('request')->willReturn(
            ['status' => 400, 'retry_after' => '', 'body' => '{"code":21610,"message":"private diagnostic"}'],
            ['status' => 403, 'retry_after' => '', 'body' => '{"code":21610,"message":"private diagnostic"}'],
            ['status' => 400, 'retry_after' => '', 'body' => '{"code":21614,"message":"private diagnostic"}']
        );
        $twilio = new Twilio($transport);

        self::assertSame(
            ['status' => 403, 'retry_after' => '', 'opt_out' => true],
            $twilio->send(self::twilio(), $this->campaign())
        );
        self::assertSame(['status' => 403, 'retry_after' => ''], $twilio->send(self::twilio(), $this->campaign()));
        self::assertSame(['status' => 400, 'retry_after' => ''], $twilio->send(self::twilio(), $this->campaign()));
    }

    private function campaign(): array
    {
        return [
            'destination' => self::VERIFICATION['destination'], 'purpose' => 'campaign',
            'text' => 'Review your saved cart at Café カート.',
            'return_url' => self::WHATSAPP['return_url_prefix'] . str_repeat('a', 128),
            'unsubscribe_url' => self::WHATSAPP['unsubscribe_url_prefix'] . str_repeat('b', 128)
        ];
    }
}
