<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Config\Backend;

use KramKit\AbandonedCartRecovery\Model\Config;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class OptionalDelay extends Value
{
    public function beforeSave()
    {
        $value = $this->getValue();
        if ($value !== '0' && $value !== 0 && !Config::validDelay($value)) {
            throw new LocalizedException(__('Enter 0 to omit the follow-up or a whole number from 15 to 10080 minutes.'));
        }
        return parent::beforeSave();
    }
}
