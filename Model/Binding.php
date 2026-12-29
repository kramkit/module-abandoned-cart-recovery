<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model;

use Magento\Framework\App\DeploymentConfig;

class Binding
{
    public function __construct(private readonly DeploymentConfig $deployment)
    {
    }

    public function recipient(array $cart): string
    {
        return $this->sign([
            'recipient', (int)$cart['store_id'], (int)$cart['entity_id'],
            (int)$cart['customer_id'], (string)$cart['email']
        ]);
    }

    public function form(string $action, string $recipient, int $mode, int $minutes, string $revision): string
    {
        return $this->sign(['form', $action, $recipient, $mode, $minutes, $revision]);
    }

    public function guest(string $purpose, array $values): string
    {
        return $this->sign(['guest', $purpose, $values]);
    }

    private function sign(array $parts): string
    {
        $key = (string)$this->deployment->get('crypt/key');
        if (trim($key) === '') {
            throw new \RuntimeException('The store encryption key is missing.');
        }
        if (($parts[0] ?? null) === 'guest') {
            // Keep guest suppression fingerprints stable when Magento appends an encryption key.
            $key = preg_split('/\s+/', trim($key))[0];
        }
        return hash_hmac('sha256', 'kramkit-cart-reminder:' . json_encode($parts, JSON_THROW_ON_ERROR), $key);
    }
}
