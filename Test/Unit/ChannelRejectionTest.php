<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Test\Unit;

use KramKit\AbandonedCartRecovery\Model\Channel\Direct\Rejection;
use KramKit\AbandonedCartRecovery\Model\Operations\Decisions;
use PHPUnit\Framework\TestCase;

final class ChannelRejectionTest extends TestCase
{
    public function testOnlyProviderSpecificCodesMapToDiagnostics(): void
    {
        foreach ([
            ['twilio', 400, 21608, 'twilio_recipient'],
            ['twilio', 400, 21606, 'twilio_sender'],
            ['whatsapp', 400, 131030, 'whatsapp_recipient'],
            ['whatsapp', 400, 132001, 'whatsapp_template'],
            ['whatsapp', 400, 132012, 'whatsapp_parameters'],
            ['whatsapp', 400, 132000, 'whatsapp_parameters'],
            ['firebase', 401, null, 'provider_access'],
            ['webpush', 403, null, 'provider_access'],
            ['webpush', 413, null, 'provider_size'],
            ['relay', 401, null, 'provider_rejected'],
            ['twilio', 400, 131030, 'provider_rejected'],
            ['whatsapp', 400, 21608, 'provider_rejected'],
            ['firebase', 400, 21608, 'provider_rejected']
        ] as [$provider, $status, $code, $reason]) {
            self::assertSame($reason, Rejection::reason($provider, $status, $code));
        }
    }

    public function testAllMappedReasonsFitTheQueueAndHaveAnOperatorLabel(): void
    {
        foreach (Rejection::REASONS as $reason) {
            self::assertContains($reason, Decisions::REASONS);
            self::assertLessThanOrEqual(32, strlen($reason));
            self::assertNotNull(Rejection::label($reason));
        }
        self::assertNull(Rejection::label('provider supplied message'));
    }
}
