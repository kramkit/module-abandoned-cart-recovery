<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Api;

use KramKit\AbandonedCartRecovery\Api\Data\RecoveryResultInterface;

interface RecoveryInterface
{
    /**
     * Execute an explicit cart recovery action for the current store and authenticated identity.
     *
     * @param string $operation
     * @param string $cartId
     * @param string $email
     * @param bool $consent
     * @param int $minutes
     * @param string $code
     * @param string $proof
     * @return \KramKit\AbandonedCartRecovery\Api\Data\RecoveryResultInterface
     */
    public function execute(
        string $operation,
        string $cartId = '',
        string $email = '',
        bool $consent = false,
        int $minutes = 0,
        string $code = '',
        string $proof = ''
    ): RecoveryResultInterface;
}
