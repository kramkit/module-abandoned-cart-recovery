<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Api\Data;

interface RecoveryLineInterface
{
    /** @return string */
    public function getName(): string;

    /** @return float */
    public function getQty(): float;

    /** @return float|null */
    public function getPrice(): ?float;

    /** @return string */
    public function getVariant(): string;

    /** @return string */
    public function getState(): string;
}
