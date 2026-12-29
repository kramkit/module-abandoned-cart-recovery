<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Api\Data;

interface RecoveryResultInterface
{
    /** @return string */
    public function getStatus(): string;

    /** @return string */
    public function getCartId(): string;

    /** @return string */
    public function getProof(): string;

    /** @return string[] */
    public function getChoices(): array;

    /** @return \KramKit\AbandonedCartRecovery\Api\Data\RecoveryLineInterface[] */
    public function getLines(): array;

    /** @return int */
    public function getCurrentCount(): int;

    /** @return string */
    public function getCurrency(): string;

    /** @return bool */
    public function getSameCart(): bool;

    /** @return int */
    public function getDelay(): int;

    /** @return string */
    public function getVersion(): string;

    /** @return bool */
    public function getPermanent(): bool;
}
