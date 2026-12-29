<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Guest;

use KramKit\AbandonedCartRecovery\Model\Guest\{Restore, Workflow};
use KramKit\AbandonedCartRecovery\ViewModel\Guest;
use Magento\Checkout\Model\Session as CartSession;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Act implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Validator $csrf,
        private readonly CartSession $checkout,
        private readonly Session $customer,
        private readonly Guest $guest,
        private readonly StoreManagerInterface $stores,
        private readonly RemoteAddress $remote,
        private readonly Workflow $workflow,
        private readonly Restore $restore,
        private readonly ManagerInterface $messages,
        private readonly RedirectFactory $redirect,
        private readonly PageFactory $pages,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): ResultInterface
    {
        $redirect = $this->redirect->create()->setPath('checkout/cart');
        try {
            if (!$this->csrf->validate($this->request)) {
                throw new \DomainException();
            }
            $store = (int)$this->stores->getStore()->getId();
            $operation = $this->post('operation');
            $code = trim($this->post('code'));
            if ($operation === 'stop') {
                $this->workflow->erase($code, $store);
                $this->messages->addSuccessMessage(__('Guest reminder data was erased. Future guest requests for this address are blocked.'));
                return $redirect;
            }
            if ($this->customer->isLoggedIn()) {
                $this->messages->addNoticeMessage(__('Open this guest link in a signed-out browser. Your account cart was not changed.'));
                return $redirect;
            }
            $id = (int)$this->checkout->getQuoteId();
            if (in_array($operation, ['request', 'cancel'], true)) {
                $offer = $this->guest->offer();
                if (!$offer || $offer['preview'] || $offer['pending'] !== ($operation === 'cancel')
                    || !hash_equals($offer['signature'], $this->post('signature'))) {
                    throw new \DomainException();
                }
                if ($operation === 'cancel') {
                    $this->workflow->cancel($id, $store);
                    $this->messages->addSuccessMessage(__('The guest reminder request was cancelled.'));
                } else {
                    $this->workflow->request($id, $store, $this->post('email'), (string)$this->remote->getRemoteAddress(),
                        $offer['delay'], $this->post('agree') === '1');
                    $this->messages->addNoticeMessage(__('If your request is eligible, follow the verification link within 24 hours.'));
                }
            } elseif ($operation === 'confirm') {
                $this->workflow->confirm($code, $store);
                $this->messages->addSuccessMessage(__('Your email is verified. One reminder is scheduled.'));
            } elseif ($operation === 'review') {
                $review = $this->restore->review($code, $store, $id);
                $page = $this->pages->create();
                $page->getConfig()->getTitle()->set(__('Review your cart'));
                $page->setHeader('Cache-Control', 'private, no-store', true);
                $page->setHeader('Referrer-Policy', 'no-referrer', true);
                $page->getLayout()->getBlock('kramkit.guest.review')->setData('review', $review)->setData('code', $code);
                return $page;
            } else {
                $quote = $this->restore->apply($code, $store, $id, $operation, $this->post('proof'));
                if ($quote) {
                    $this->checkout->replaceQuote($quote);
                }
                $this->messages->addSuccessMessage($quote ? __('Your cart was updated. Please review it before checkout.')
                    : __('Your current cart was kept.'));
            }
        } catch (\Throwable $error) {
            if (!$error instanceof \DomainException) {
                $this->logger->error('Guest cart action could not complete.', ['type' => $error::class]);
            }
            $this->messages->addErrorMessage(__('The request expired or the cart changed. Check your cart and try again.'));
        }
        return $redirect;
    }

    private function post(string $field): string
    {
        $value = $this->request->getPostValue($field);
        return is_string($value) ? $value : '';
    }
}
