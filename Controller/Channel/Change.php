<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Channel;

use KramKit\AbandonedCartRecovery\Model\Channel\Enrollment;
use KramKit\AbandonedCartRecovery\Model\Channel\Settings;
use Magento\Customer\Controller\AccountInterface;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Change implements AccountInterface, HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly Validator $validator,
        private readonly Session $session,
        private readonly StoreManagerInterface $stores,
        private readonly Enrollment $enrollment,
        private readonly ManagerInterface $messages,
        private readonly RedirectFactory $redirects,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): ?Redirect
    {
        $redirect = $this->redirects->create()->setPath('cartrecovery/channel/index', ['_secure' => true]);
        $channel = $this->request->getParam('channel');
        if (!$this->session->isLoggedIn() || !$this->validator->validate($this->request)
            || !in_array($channel, Settings::RELAYS, true)
        ) {
            return $redirect;
        }

        $customer = (int)$this->session->getCustomerId();
        $store = (int)$this->stores->getStore()->getId();
        $operation = $this->request->getParam('operation');
        try {
            if ($operation === 'revoke') {
                $this->enrollment->revoke($store, $customer, $channel);
                $this->messages->addSuccessMessage(__('Permission was withdrawn for this channel.'));
            } elseif ($operation === 'request') {
                $destination = $this->request->getParam('destination');
                if (is_string($destination) && $this->request->getParam('permission') === '1'
                    && $this->enrollment->request($store, $customer, $channel, $destination)
                ) {
                    $this->messages->addSuccessMessage(__('Verification requested. Enter the code when it arrives.'));
                } else {
                    $this->messages->addErrorMessage(__('Verification is unavailable. Check your destination and preferences, or try later.'));
                }
            } elseif ($operation === 'confirm') {
                $code = $this->request->getParam('code');
                if (is_string($code) && $this->enrollment->confirm($store, $customer, $channel, $code)) {
                    $this->messages->addSuccessMessage(__('Your cart recovery channel is verified.'));
                } else {
                    $this->messages->addErrorMessage(__('The code was invalid, expired, or unavailable.'));
                }
            }
        } catch (\Throwable $error) {
            $this->logger->error('Cart recovery channel permission could not be updated.', ['type' => $error::class]);
            $this->messages->addErrorMessage(__('We could not update your preferences. Try again later.'));
        }
        return $redirect;
    }
}
