<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Headless;

use KramKit\AbandonedCartRecovery\Api\{RecoveryInterface, Data\RecoveryResultInterface};
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\AuthorizationException;

class Service implements RecoveryInterface
{
    public function __construct(private readonly Actions $actions, private readonly UserContextInterface $context)
    {
    }

    public function execute(
        string $operation,
        string $cartId = '',
        string $email = '',
        bool $consent = false,
        int $minutes = 0,
        string $code = '',
        string $proof = ''
    ): RecoveryResultInterface {
        $customer = match ((int)$this->context->getUserType()) {
            UserContextInterface::USER_TYPE_CUSTOMER => (int)$this->context->getUserId(),
            UserContextInterface::USER_TYPE_GUEST => 0,
            default => throw new AuthorizationException(__('Use guest or customer access.'))
        };
        return new RecoveryResult($this->actions->run($customer,
            compact('operation', 'cartId', 'email', 'consent', 'minutes', 'code', 'proof')));
    }
}
