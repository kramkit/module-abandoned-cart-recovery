<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Cart;

use KramKit\AbandonedCartRecovery\Model\Requests;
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
        private readonly Validator $validator,
        private readonly Customer $customer,
        private readonly Checkout $checkout,
        private readonly StoreManagerInterface $stores,
        private readonly Requests $requests,
        private readonly ManagerInterface $messages,
        private readonly RedirectFactory $redirect,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Redirect
    {
        $return = $this->redirect->create()->setPath('checkout/cart');
        $signature = $this->request->getParam('signature');
        if (!is_string($signature) || !$this->validator->validate($this->request) || !$this->customer->isLoggedIn()) {
            $this->messages->addErrorMessage(__('Sign in and refresh your cart to manage reminders.'));
            return $return;
        }
        try {
            $result = $this->requests->change(
                (int)$this->checkout->getQuoteId(),
                (int)$this->customer->getCustomerId(),
                (int)$this->stores->getStore()->getId(),
                $signature
            );
            $this->messages->addSuccessMessage(match ($result) {
                'cancelled' => __('Your cart reminder was cancelled.'),
                'preview' => __('Preview scheduled. No email will be sent.'),
                'requested' => __('Your one-time cart reminder is scheduled.')
            });
        } catch (\DomainException) {
            $this->messages->addErrorMessage(__('This reminder option has changed. Please review your cart.'));
        } catch (\Throwable $error) {
            $this->logger->error('Could not change a cart reminder.', ['type' => $error::class]);
            $this->messages->addErrorMessage(__('We could not update your reminder. Please try again later.'));
        }
        return $return;
    }
}
