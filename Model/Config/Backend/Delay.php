<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Config\Backend;

use KramKit\AbandonedCartRecovery\Model\Config;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class Delay extends Value
{
    public function beforeSave()
    {
        $delay = Config::validDelay($this->getValue());
        if ($delay === 0) {
            throw new LocalizedException(__('Reminder delay must be a whole number from 15 to 10080 minutes.'));
        }
        $this->setValue((string)$delay);
        return parent::beforeSave();
    }
}
