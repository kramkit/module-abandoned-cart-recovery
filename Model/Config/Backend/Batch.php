<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Config\Backend;

use KramKit\AbandonedCartRecovery\Model\Config;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class Batch extends Value
{
    public function beforeSave()
    {
        $size = Config::validBatch($this->getValue());
        if (!$size) {
            throw new LocalizedException(__('Enter a worker batch size from 1 to 2000.'));
        }
        $this->setValue((string)$size);
        return parent::beforeSave();
    }
}
