<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Block\Adminhtml\Config;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

class VapidKeys extends Field
{
    protected function _getElementHtml(AbstractElement $element)
    {
        $present = (bool)$element->getValue();
        return sprintf(
            '<select id="%s" name="%s" class="select admin__control-select"%s>'
            . '<option value="%s">%s</option><option value="generate">%s</option></select>',
            $this->escapeHtmlAttr($element->getHtmlId()),
            $this->escapeHtmlAttr($element->getName()),
            $element->getDisabled() || $element->getReadonly() ? ' disabled' : '',
            $present ? '******' : '',
            $this->escapeHtml($present ? __('Keep current keys') : __('No keys generated')),
            $this->escapeHtml($present ? __('Replace keys and require new subscriptions') : __('Generate keys on save'))
        );
    }
}
