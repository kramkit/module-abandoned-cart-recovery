<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Guest;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\{Page, PageFactory};

class Index implements HttpGetActionInterface
{
    public function __construct(private readonly PageFactory $pages)
    {
    }

    public function execute(): Page
    {
        $page = $this->pages->create();
        $page->getConfig()->getTitle()->set(__('Your cart reminder'));
        $page->setHeader('Cache-Control', 'private, no-store', true);
        $page->setHeader('Referrer-Policy', 'no-referrer', true);
        return $page;
    }
}
