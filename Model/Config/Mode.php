<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Config;

use KramKit\AbandonedCartRecovery\Model\Config;
use Magento\Framework\Data\OptionSourceInterface;

class Mode implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => Config::OFF, 'label' => __('Off')],
            ['value' => Config::PREVIEW, 'label' => __('Preview (dry run)')],
            ['value' => Config::LIVE, 'label' => __('Live')],
        ];
    }
}
