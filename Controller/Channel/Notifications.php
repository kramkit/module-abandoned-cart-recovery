<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Channel;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;

/** Serve a same-origin, narrowly scoped worker even when static assets use a CDN. */
class Notifications implements HttpGetActionInterface
{
    public function __construct(private readonly RawFactory $results)
    {
    }

    public function execute(): Raw
    {
        $script = file_get_contents(__DIR__ . '/../../view/frontend/web/js/notification-worker.js');
        if ($script === false) {
            throw new \RuntimeException('Notification worker is unavailable.');
        }
        return $this->results->create()
            ->setHeader('Content-Type', 'application/javascript; charset=utf-8', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true)
            ->setHeader('Cache-Control', 'no-cache', true)
            ->setContents($script);
    }
}
