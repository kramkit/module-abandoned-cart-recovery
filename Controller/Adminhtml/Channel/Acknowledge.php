<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Adminhtml\Channel;

use KramKit\AbandonedCartRecovery\Model\Channel\Review;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;

class Acknowledge extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    public function __construct(
        Action\Context $context,
        private readonly Review $review,
        private readonly Validator $validator
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $store = filter_var($this->getRequest()->getParam('store'), FILTER_VALIDATE_INT);
        $dispatch = $this->getRequest()->getParam('dispatch_id');
        if ($store && is_string($dispatch) && $this->validator->validate($this->getRequest())
            && $this->review->acknowledge($store, $dispatch)
        ) {
            $this->messageManager->addSuccessMessage(__('The dispatch was marked as reviewed.'));
        } else {
            $this->messageManager->addErrorMessage(__('This dispatch is unavailable for review.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', ['store' => $store ?: null]);
    }
}
