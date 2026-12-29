<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Channel\Direct;

use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Framework\Exception\LocalizedException;

class VapidKeys extends Encrypted
{
    public function beforeSave()
    {
        if ($this->getValue() === 'generate') {
            try {
                $this->setValue(json_encode(WebPush::generateKeys(), JSON_THROW_ON_ERROR));
            } catch (\Throwable) {
                throw new LocalizedException(__('Cannot generate Web Push keys. Check the Web Push Composer dependency and OpenSSL.'));
            }
        } elseif (!preg_match('/\A\**\z/D', (string)$this->getValue())) {
            throw new LocalizedException(__('Select a Web Push key action.'));
        }
        parent::beforeSave();
    }
}
