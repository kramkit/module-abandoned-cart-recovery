<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

final class TemplateTest
{
    public static function arm(string $recipientKey, int $campaign, int $revision, int $step): string
    {
        $bucket = hash('sha256', "email-template/$campaign/$revision/$step/$recipientKey", true);
        return ord($bucket[0]) < 128 ? 'A' : 'B';
    }
}
