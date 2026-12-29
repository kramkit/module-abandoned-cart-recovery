<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Channel;

use KramKit\AbandonedCartRecovery\Model\Channel\Feedback as Receiver;
use KramKit\AbandonedCartRecovery\Model\Channel\Protocol;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Feedback implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly StoreManagerInterface $stores,
        private readonly Receiver $feedback,
        private readonly RawFactory $results,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Raw
    {
        $response = $this->results->create()->setHeader('Cache-Control', 'no-store', true)->setContents('');
        if (!$this->request->isSecure()) {
            return $response->setHttpResponseCode(403);
        }
        $type = explode(';', (string)$this->request->getHeader('Content-Type'), 2)[0];
        $length = (int)$this->request->getHeader('Content-Length');
        if (strtolower(trim($type)) !== 'application/json') {
            return $response->setHttpResponseCode(415);
        }
        if ($length > Protocol::MAX_FEEDBACK_BYTES) {
            return $response->setHttpResponseCode(413);
        }
        try {
            $status = $this->feedback->receive(
                (int)$this->stores->getStore()->getId(),
                (string)$this->request->getHeader('X-KramKit-Timestamp'),
                (string)$this->request->getHeader('X-KramKit-Signature'),
                (string)$this->request->getContent()
            );
        } catch (\Throwable $error) {
            $this->logger->error('Cart recovery relay feedback could not be applied.', ['type' => $error::class]);
            $status = 503;
        }
        return $response->setHttpResponseCode($status);
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // This relay route authenticates each payload with a timestamped, store-scoped signature.
        return true;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }
}
