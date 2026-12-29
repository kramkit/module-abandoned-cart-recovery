<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Catalog;

use Magento\Framework\App\Area;
use Magento\Framework\View\Element\TemplateFactory;

class EmailSummary
{
    public function __construct(private readonly TemplateFactory $templates)
    {
    }

    public function html(array $summary): string
    {
        if (empty($summary['items'])) {
            return '';
        }
        return $this->templates->create(['data' => ['area' => Area::AREA_FRONTEND, 'summary' => $summary]])
            ->setTemplate('KramKit_AbandonedCartRecovery::catalog/summary.phtml')->toHtml();
    }
}
