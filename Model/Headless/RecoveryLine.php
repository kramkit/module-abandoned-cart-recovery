<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Headless;

use KramKit\AbandonedCartRecovery\Api\Data\RecoveryLineInterface;

class RecoveryLine implements RecoveryLineInterface
{
    public function __construct(private readonly array $data)
    {
    }

    public function getName(): string
    {
        return $this->data['name'] ?? '';
    }

    public function getQty(): float
    {
        return $this->data['qty'] ?? 0.0;
    }

    public function getPrice(): ?float
    {
        return $this->data['price'] ?? null;
    }

    public function getVariant(): string
    {
        return $this->data['variant'] ?? '';
    }

    public function getState(): string
    {
        return $this->data['state'] ?? '';
    }
}
