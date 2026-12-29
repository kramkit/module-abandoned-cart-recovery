<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Campaign;

use KramKit\AbandonedCartRecovery\Model\Campaign\{DeliveryGuard, Permissions, Signatures};
use Magento\Customer\Controller\AccountInterface;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Resume implements AccountInterface, HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly Session $customer,
        private readonly StoreManagerInterface $stores,
        private readonly Signatures $signatures,
        private readonly DeliveryGuard $guard,
        private readonly Permissions $permissions,
        private readonly RedirectFactory $redirect,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): ?Redirect
    {
        $response = $this->redirect->create()->setPath('checkout/cart');
        $response->setHeader('Cache-Control', 'private, no-store', true);
        $response->setHeader('Referrer-Policy', 'no-referrer', true);
        $token = $this->request->getParam('token');
        if (!is_string($token) || !$this->customer->isLoggedIn()) {
            return $response;
        }
        try {
            $storeId = (int)$this->stores->getStore()->getId();
            $customerId = (int)$this->customer->getCustomerId();
            $key = $this->signatures->identify('resume', $storeId, $token);
            $context = $key === null ? null : $this->guard->context($storeId, $customerId, $key, false);
            $consent = $this->permissions->current($storeId, $customerId);
            if ($context && $context['delivery']['status'] === 'submitted' && $consent) {
                $row = $context['enrollment'];
                if (hash_equals($row['recipient_key'], $consent['recipient_key'])
                    && (int)$row['consent_revision'] === (int)$consent['revision']
                ) {
                    $this->guard->returned($storeId, $customerId, $key);
                }
            }
        } catch (\Throwable $error) {
            $this->logger->error('Could not record authenticated campaign return.', ['type' => $error::class]);
        }
        return $response;
    }
}
