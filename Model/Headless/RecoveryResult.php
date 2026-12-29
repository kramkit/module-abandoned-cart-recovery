<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Headless;

use KramKit\AbandonedCartRecovery\Api\Data\RecoveryResultInterface;

class RecoveryResult implements RecoveryResultInterface
{
    public function __construct(private readonly array $data)
    {
    }

    public function getStatus(): string
    {
        return $this->data['status'] ?? '';
    }

    public function getCartId(): string
    {
        return $this->data['cart_id'] ?? '';
    }

    public function getProof(): string
    {
        return $this->data['proof'] ?? '';
    }

    public function getChoices(): array
    {
        return $this->data['choices'] ?? [];
    }

    public function getLines(): array
    {
        return array_map(static fn (array $line) => new RecoveryLine($line), $this->data['lines'] ?? []);
    }

    public function getCurrentCount(): int
    {
        return $this->data['current_count'] ?? 0;
    }

    public function getCurrency(): string
    {
        return $this->data['currency'] ?? '';
    }

    public function getSameCart(): bool
    {
        return $this->data['same_cart'] ?? false;
    }

    public function getDelay(): int
    {
        return $this->data['delay'] ?? 0;
    }

    public function getVersion(): string
    {
        return $this->data['version'] ?? '';
    }

    public function getPermanent(): bool
    {
        return $this->data['permanent'] ?? false;
    }
}
