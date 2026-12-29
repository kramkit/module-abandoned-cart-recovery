<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Channel;

use Magento\Customer\Controller\AccountInterface;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Index implements AccountInterface, HttpGetActionInterface
{
    public function __construct(private readonly PageFactory $pages)
    {
    }

    public function execute(): ?Page
    {
        $page = $this->pages->create();
        $page->getConfig()->getTitle()->set(__('Cart Recovery Channels'));
        $page->setHeader('Cache-Control', 'no-store', true);
        $page->setHeader('Referrer-Policy', 'no-referrer', true);
        return $page;
    }
}
