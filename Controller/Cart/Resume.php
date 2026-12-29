<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Cart;

use Magento\Customer\Controller\AccountInterface;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;

/** Magento authenticates this account route. Only the current account's native cart is opened. */
class Resume implements AccountInterface, HttpGetActionInterface
{
    public function __construct(private readonly RedirectFactory $redirect)
    {
    }

    // The customer account plugin sets the login redirect and returns null for signed-out visitors.
    public function execute(): ?Redirect
    {
        return $this->redirect->create()->setPath('checkout/cart');
    }
}
