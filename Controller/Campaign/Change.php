<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Campaign;

use KramKit\AbandonedCartRecovery\Model\Campaign\Permissions;
use Magento\Checkout\Model\Session as Checkout;
use Magento\Customer\Model\Session as Customer;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Change implements HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly Validator $formKey,
        private readonly Customer $customer,
        private readonly Checkout $checkout,
        private readonly StoreManagerInterface $stores,
        private readonly Permissions $permissions,
        private readonly ManagerInterface $messages,
        private readonly RedirectFactory $redirect,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Redirect
    {
        $return = $this->redirect->create()->setPath('checkout/cart');
        $signature = $this->request->getParam('signature');
        $operation = $this->request->getParam('operation');
        if (!is_string($signature) || !is_string($operation) || !$this->formKey->validate($this->request)
            || !$this->customer->isLoggedIn()
        ) {
            $this->messages->addErrorMessage(__('Sign in and refresh your cart to manage cart marketing.'));
            return $return;
        }
        try {
            $result = $this->permissions->change((int)$this->checkout->getQuoteId(),
                (int)$this->customer->getCustomerId(), (int)$this->stores->getStore()->getId(), $operation, $signature);
            $this->messages->addSuccessMessage($result === 'allowed'
                ? __('You opted in to cart marketing for this store.')
                : __('You withdrew your cart marketing permission for this store.'));
        } catch (\DomainException $error) {
            $this->messages->addErrorMessage(__($error->getMessage()));
        } catch (\Throwable $error) {
            $this->logger->error('Could not update cart marketing permission.', ['type' => $error::class]);
            $this->messages->addErrorMessage(__('We could not save your cart marketing preference. Try again.'));
        }
        return $return;
    }
}
