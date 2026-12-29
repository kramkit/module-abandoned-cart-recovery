<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Adminhtml\Operations;

use KramKit\AbandonedCartRecovery\Model\Operations\Filters;
use KramKit\AbandonedCartRecovery\Model\Operations\Suppressions;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Psr\Log\LoggerInterface;

class Suppression extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_AbandonedCartRecovery::operations_suppression';

    public function __construct(
        Action\Context $context,
        private readonly Suppressions $suppressions,
        private readonly Filters $filters,
        private readonly Validator $validator,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $filter = $this->filters->read($this->getRequest(), time(), $this->filters->stores());
        $redirect = $this->resultRedirectFactory->create()->setPath('*/*/index', [
            '_query' => array_intersect_key($filter, array_flip(['store', 'source', 'status', 'from', 'to']))
        ]);
        $post = $this->getRequest()->getPostValue();
        $email = $post['email'] ?? null;
        $intent = $post['intent'] ?? null;
        if (!is_string($post['form_key'] ?? null) || !$this->validator->validate($this->getRequest()) || $filter['store'] === null
            || !is_string($email) || !is_string($intent)
        ) {
            $this->messageManager->addErrorMessage(__('This suppression request is unavailable. Reload the form.'));
            return $redirect;
        }

        try {
            if ($intent === 'lookup') {
                $this->showLookup($this->suppressions->lookup($email));
            } elseif (($post['confirm'] ?? null) === '1' && in_array($intent, Suppressions::BLOCKS, true)) {
                $this->suppressions->block($email, $intent);
                $message = match ($intent) {
                    'hard_bounce' => __('Hard bounce recorded for native cart recovery email across store views.'),
                    'service_opt_out' => __('Requested cart recovery email is permanently blocked across store views.'),
                    'marketing_opt_out' => __('Cart recovery marketing opt-out recorded across store views.')
                };
                $this->messageManager->addSuccessMessage($message);
            } else {
                $this->messageManager->addErrorMessage(__('Select and confirm a permanent suppression before recording it.'));
            }
        } catch (\InvalidArgumentException) {
            $this->messageManager->addErrorMessage(__('Enter a valid email address.'));
        } catch (\Throwable $error) {
            // Adapter errors can contain SQL with request data. Log only the exception type.
            $this->logger->error('Cart recovery email suppression failed.', ['type' => $error::class]);
            $this->messageManager->addErrorMessage(__('The suppression request could not be completed.'));
        }
        return $redirect;
    }

    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    private function showLookup(array $state): void
    {
        $blocked = __('Blocked');
        $absent = __('No address block recorded');
        $this->messageManager->addNoticeMessage(__(
            'Requested email — %1. Guest request block — %2. Marketing email — %3. Campaign marketing opt-out — %4.',
            $state['service'] ? $blocked : $absent,
            $state['guest_request'] ? $blocked : $absent,
            $state['marketing_email'] ? $blocked : $absent,
            $state['campaign_opt_out'] ? $blocked : $absent
        ));
    }
}
