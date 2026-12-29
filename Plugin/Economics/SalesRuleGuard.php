<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Plugin\Economics;

use KramKit\AbandonedCartRecovery\Model\Economics\Incentives;
use Magento\Quote\Model\Quote\Address;
use Magento\SalesRule\Model\Quote\GetCouponCodes;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Utility;

class SalesRuleGuard
{
    public function __construct(
        private readonly Incentives $incentives,
        private readonly GetCouponCodes $codes
    ) {
    }

    public function aroundCanProcessRule(Utility $subject, callable $proceed, Rule $rule, Address $address): bool
    {
        $quote = $address->getQuote();
        $codes = $this->codes->execute($quote);
        foreach ($codes as $code) {
            $offer = $this->incentives->resolve($code);
            if ($offer === null) {
                continue;
            }
            return count($codes) === 1 && $this->incentives->canApply($offer, $quote, $rule)
                && $proceed($rule, $address);
        }

        return $proceed($rule, $address);
    }
}
