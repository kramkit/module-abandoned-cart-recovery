<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Campaign;

use KramKit\AbandonedCartRecovery\Model\Campaign\Permissions;
use KramKit\AbandonedCartRecovery\Model\Campaign\Signatures;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Store\Model\StoreManagerInterface;

class Oneclick implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly StoreManagerInterface $stores,
        private readonly Signatures $signatures,
        private readonly Permissions $permissions,
        private readonly RawFactory $responses
    ) {
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return new InvalidRequestException($this->response(400));
    }

    public function validateForCsrf(RequestInterface $request): bool
    {
        return $request === $this->request && $this->recipient((int)$this->stores->getStore()->getId()) !== null;
    }

    private function response(int $status): Raw
    {
        $result = $this->responses->create();
        $result->setHeader('Cache-Control', 'private, no-store', true);
        $result->setHeader('Referrer-Policy', 'no-referrer', true);
        $result->setContents('');
        return $result->setHttpResponseCode($status);
    }

    private function recipient(int $store): ?string
    {
        $type = strtolower(trim(explode(';', (string)$this->request->getHeader('Content-Type'), 2)[0]));
        $token = $this->request->getQuery('token');
        if ($store < 1 || !$this->request->isPost() || !$this->request->isSecure()
            || !in_array($type, ['application/x-www-form-urlencoded', 'multipart/form-data'], true)
            || $this->request->getPostValue('List-Unsubscribe') !== 'One-Click' || !is_string($token)
        ) {
            return null;
        }
        return $this->signatures->identify('oneclick', $store, $token);
    }

    public function execute(): Raw
    {
        $store = (int)$this->stores->getStore()->getId();
        $key = $this->recipient($store);
        if (!$key || !$this->permissions->unsubscribe($store, $this->signatures->token('unsubscribe', $store, $key))) {
            return $this->response(400);
        }
        return $this->response(204);
    }
}
