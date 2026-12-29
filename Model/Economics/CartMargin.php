<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Economics;

class CartMargin
{
    /**
     * Incentives use attributable, positive unit costs and simple or virtual priced lines.
     * Magento compound-product costs can live on a different line from the price.
     */
    public function permits(iterable $items, int $discountCents, int $marginBasisPoints): bool
    {
        $subtotal = $cost = 0.0;
        foreach ($items as $line) {
            if (!in_array($line['product_type'], ['simple', 'virtual', 'downloadable'], true)
                || (float)$line['base_cost'] <= 0 || (float)$line['quantity'] <= 0
                || (float)$line['base_row_total'] < 0) {
                return false;
            }
            $subtotal += (float)$line['base_row_total'];
            $cost += (float)$line['base_cost'] * (float)$line['quantity'];
        }
        $net = $subtotal - $discountCents / 100;
        return $net > 0 && $net - $cost >= $net * $marginBasisPoints / 10000;
    }
}
