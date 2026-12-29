<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Series;

use KramKit\AbandonedCartRecovery\Model\GuestSeries\{ReturnCart, Workflow};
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
        private readonly StoreManagerInterface $stores,
        private readonly RemoteAddress $remote,
        private readonly Workflow $workflow,
        private readonly ReturnCart $restore,
        private readonly ManagerInterface $messages,
        private readonly RedirectFactory $redirect,
        private readonly PageFactory $pages,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): ResultInterface
    {
        $redirect = $this->redirect->create()->setPath('checkout/cart');
        $redirect->setHeader('Referrer-Policy', 'no-referrer', true);
        try {
            if (!$this->csrf->validate($this->request) || !$this->request->isSecure()) {
                throw new \DomainException();
            }
            if ($this->customer->isLoggedIn()) {
                $this->messages->addNoticeMessage(__('Open your guest cart link in a signed-out browser.'));
                return $redirect;
            }
            $store = (int)$this->stores->getStore()->getId();
            $id = (int)$this->checkout->getQuoteId();
            $code = trim($this->post('code'));
            $operation = $this->post('operation');
            switch ($operation) {
                case 'request':
                    $this->workflow->request($id, $store, $this->post('email'), (string)$this->remote->getRemoteAddress(),
                        $this->post('proof'), $this->post('agree') === '1');
                    $this->messages->addNoticeMessage(__('If your request is eligible, check your inbox for a link to confirm within 24 hours.'));
                    break;
                case 'withdraw':
                    $this->workflow->withdraw($id, $store, $this->post('proof'));
                    $this->messages->addSuccessMessage(__('Follow-ups for this guest cart have stopped.'));
                    break;
                case 'confirm':
                    $this->workflow->confirm($code, $store);
                    $this->messages->addSuccessMessage(__('Your guest cart follow-ups are confirmed.'));
                    break;
                case 'review':
                    $review = $this->restore->review($code, $store, $id);
                    $page = $this->pages->create();
                    $page->getConfig()->getTitle()->set(__('Review your guest cart'));
                    $page->setHeader('Cache-Control', 'private, no-store', true);
                    $page->setHeader('Referrer-Policy', 'no-referrer', true);
                    $page->getLayout()->getBlock('kramkit.guest.series.review')->setData('review', $review)->setData('code', $code);
                    return $page;
                case 'keep':
                case 'merge':
                case 'replace':
                    $quote = $this->restore->apply($code, $store, $id, $operation, $this->post('proof'));
                    if ($quote) {
                        $this->checkout->replaceQuote($quote);
                    }
                    $this->messages->addSuccessMessage($quote ? __('Your cart was updated. Please review it before checkout.')
                        : __('Your current cart was kept.'));
                    break;
                default:
                    throw new \DomainException();
            }
        } catch (\Throwable $error) {
            if (!$error instanceof \DomainException) {
                $this->logger->error('Guest cart marketing action could not complete.', ['type' => $error::class]);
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
