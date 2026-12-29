<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Campaign;

use KramKit\AbandonedCartRecovery\Model\Campaign\Permissions;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Confirm implements HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly Validator $formKey,
        private readonly StoreManagerInterface $stores,
        private readonly Permissions $permissions,
        private readonly ManagerInterface $messages,
        private readonly RedirectFactory $redirect,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Redirect
    {
        $response = $this->redirect->create()->setPath('cartrecovery/campaign/unsubscribe');
        $response->setHeader('Referrer-Policy', 'no-referrer', true);
        $token = $this->request->getParam('token');
        try {
            if (is_string($token) && $this->formKey->validate($this->request)
                && $this->permissions->unsubscribe((int)$this->stores->getStore()->getId(), $token)
            ) {
                $this->messages->addSuccessMessage(__('You are permanently unsubscribed from cart marketing.'));
            } else {
                $this->messages->addErrorMessage(__('Open your cart marketing email and try its unsubscribe link again.'));
            }
        } catch (\Throwable $error) {
            $this->logger->error('Could not unsubscribe cart marketing recipient.', ['type' => $error::class]);
            $this->messages->addErrorMessage(__('We could not save your preference. Open the unsubscribe link and try again.'));
        }
        return $response;
    }
}
