<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Campaign;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Unsubscribe implements HttpGetActionInterface
{
    public function __construct(private readonly PageFactory $pages)
    {
    }

    public function execute(): Page
    {
        $page = $this->pages->create();
        $page->getConfig()->getTitle()->set(__('Cart Marketing Preferences'));
        $page->getConfig()->setRobots('NOINDEX,NOFOLLOW');
        $page->setHeader('Cache-Control', 'private, no-store', true);
        $page->setHeader('Referrer-Policy', 'no-referrer', true);
        return $page;
    }
}
