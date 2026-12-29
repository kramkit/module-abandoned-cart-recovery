<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

use Magento\Framework\App\DeploymentConfig;

class Signatures
{
    public function __construct(private readonly DeploymentConfig $deployment)
    {
    }

    public function recipient(string $email): string
    {
        return $this->sign('recipient', strtolower(trim($email)));
    }

    public function sign(string $purpose, string ...$parts): string
    {
        // Magento appends new encryption keys during rotations. Use the stable first key for fingerprints.
        $keys = preg_split('/\s+/', trim((string)$this->deployment->get('crypt/key')), -1, PREG_SPLIT_NO_EMPTY);
        if (!$keys) {
            throw new \RuntimeException('The store signing key is missing.');
        }
        return hash_hmac('sha256', json_encode([$purpose, ...$parts], JSON_THROW_ON_ERROR), $keys[0]);
    }

    public function token(string $purpose, int $storeId, string $id): string
    {
        return $id . $this->sign($purpose, (string)$storeId, $id);
    }

    public function identify(string $purpose, int $storeId, string $token): ?string
    {
        if (!preg_match('/^[a-f0-9]{128}$/D', $token)) {
            return null;
        }
        $id = substr($token, 0, 64);
        return hash_equals($this->token($purpose, $storeId, $id), $token) ? $id : null;
    }
}
