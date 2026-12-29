<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\GuestSeries;

use KramKit\AbandonedCartRecovery\Model\{Binding, Storage};
use KramKit\AbandonedCartRecovery\Model\Guest\{Rebuild, Restore};
use Magento\Quote\Api\CartRepositoryInterfaceFactory;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Magento\Quote\Model\ResourceModel\Quote\QuoteIdMask;
use Magento\Store\Model\StoreManagerInterface;

class ReturnCart extends Restore
{
    public function __construct(
        ReturnRecords $records,
        Rebuild $rebuild,
        Storage $storage,
        Binding $binding,
        StoreManagerInterface $stores,
        QuoteIdMaskFactory $masks,
        QuoteIdMask $maskResource,
        CartRepositoryInterfaceFactory $carts
    ) {
        parent::__construct($records, $rebuild, $storage, $binding, $stores, $masks, $maskResource, $carts);
    }
}
