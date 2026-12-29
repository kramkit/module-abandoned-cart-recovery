<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Adminhtml\Operations;

use KramKit\AbandonedCartRecovery\Model\Operations\Decisions;
use KramKit\AbandonedCartRecovery\Model\Operations\Filters;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;

class Export extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_AbandonedCartRecovery::operations_export';

    public function __construct(
        Action\Context $context,
        private readonly Filters $filters,
        private readonly Decisions $decisions,
        private readonly RawFactory $raw
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $filter = $this->filters->read($this->getRequest(), time(), $this->filters->stores());
        if ($filter['store'] === null || $filter['range'] === null) {
            $this->messageManager->addErrorMessage(__('Select a valid store view and UTC date range before exporting.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        }
        $csv = $this->decisions->csv($filter);
        $suffix = $csv['truncated'] ? '-first-' . Filters::ROW_LIMIT : '';
        $filename = 'recovery-decisions-' . $filter['store'] . '-' . $filter['source']
            . '-' . $filter['from'] . '-to-' . $filter['to'] . $suffix . '.csv';

        return $this->raw->create()
            ->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"', true)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true)
            ->setContents($csv['contents']);
    }

    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }
}
