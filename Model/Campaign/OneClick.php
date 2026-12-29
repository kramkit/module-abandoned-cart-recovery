<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class OneClick
{
    public const CONFIG = 'kramkit_cart_recovery/campaign/one_click';

    public function __construct(
        private readonly ScopeConfigInterface $scope,
        private readonly StoreManagerInterface $stores,
        private readonly Signatures $signatures
    ) {
    }

    public function attach(EmailMessageInterface $message, string $publicUrl, int $storeId): void
    {
        if (!$this->scope->isSetFlag(self::CONFIG, ScopeInterface::SCOPE_STORE, $storeId)) {
            return;
        }
        parse_str((string)parse_url($publicUrl, PHP_URL_QUERY), $query);
        $id = is_string($query['token'] ?? null)
            ? $this->signatures->identify('unsubscribe', $storeId, $query['token']) : null;
        if (!$id || !is_callable([$message, 'getSymfonyMessage'])) {
            throw new \RuntimeException('Cannot prepare one-click unsubscribe headers.');
        }
        // A confirmation URL from the body cannot authorize the mailbox POST endpoint.
        $url = $this->stores->getStore($storeId)->getUrl('cartrecovery/campaign/oneclick', [
            '_nosid' => true, '_secure' => true, '_scope_to_url' => true,
            '_query' => ['token' => $this->signatures->token('oneclick', $storeId, $id)],
        ]);
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !parse_url($url, PHP_URL_HOST)
            || strlen($url) > 940 || preg_match('/[^\x21-\x7E]|[<>]/', $url)
        ) {
            throw new \RuntimeException('One-click unsubscribe requires a secure public storefront URL.');
        }
        $headers = $message->getSymfonyMessage()->getHeaders();
        if ($headers->has('List-Unsubscribe') || $headers->has('List-Unsubscribe-Post')) {
            throw new \RuntimeException('The mail transport already owns unsubscribe headers.');
        }
        $headers->addTextHeader('List-Unsubscribe', '<' . $url . '>');
        $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
    }
}
