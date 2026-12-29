<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Economics;

class Revenue
{
    public function order(array $order, array $items, array $refunds): array
    {
        $value = ['revenue' => 0.0, 'discount' => 0.0, 'cost' => 0.0, 'retained_lines' => 0, 'covered_lines' => 0];
        if ($order['state'] === 'canceled') {
            return $value;
        }
        $children = [];
        foreach ($items as $item) {
            if ($item['parent_item_id']) {
                $children[(int)$item['parent_item_id']][] = $item;
            }
        }
        $dynamic = [];
        foreach ($items as $item) {
            if ($item['product_type'] === 'bundle' && (float)$item['row_total'] === 0.0) {
                foreach ($children[(int)$item['item_id']] ?? [] as $child) {
                    if ((float)$child['row_total'] > 0) {
                        $dynamic[(int)$item['item_id']] = true;
                        break;
                    }
                }
            }
        }
        $rate = $order['base_currency_code'] === $order['order_currency_code']
            ? 1.0 : (float)$order['base_to_order_rate'];
        foreach ($items as $item) {
            $id = (int)$item['item_id'];
            if (($item['parent_item_id'] && !isset($dynamic[(int)$item['parent_item_id']])) || isset($dynamic[$id])) {
                continue;
            }
            $ordered = (float)$item['qty_ordered'];
            if ($ordered <= 0) {
                continue;
            }
            $afterCancel = max(0.0, $ordered - (float)$item['qty_canceled']);
            $refund = $refunds[$id] ?? ['net' => 0.0, 'discount' => 0.0, 'quantity' => 0.0];
            $value['discount'] += max(0.0, (float)$item['discount_amount'] * $afterCancel / $ordered - $refund['discount']);
            $net = (float)$item['row_total'] - (float)$item['discount_amount']
                + (float)$item['discount_tax_compensation_amount'];
            $value['revenue'] += max(0.0, $net * $afterCancel / $ordered - $refund['net']);
            $retained = max(0.0, $afterCancel - $refund['quantity']);
            if ($retained > 0) {
                ++$value['retained_lines'];
                $cost = $this->lineCost($item, $children[$id] ?? []);
                if ($cost > 0 && $rate > 0) {
                    ++$value['covered_lines'];
                    $value['cost'] += $cost * $retained / $ordered * $rate;
                }
            }
        }
        return $value;
    }

    private function lineCost(array $item, array $children): float
    {
        // Configurable variants and fixed-price bundle selections can own the product cost.
        if ($children && in_array($item['product_type'], ['configurable', 'bundle'], true)) {
            $cost = 0.0;
            foreach ($children as $child) {
                if ((float)$child['base_cost'] <= 0 || (float)$child['qty_ordered'] <= 0) {
                    return 0.0;
                }
                $cost += (float)$child['base_cost'] * (float)$child['qty_ordered'];
            }
            return $cost;
        }
        return (float)$item['base_cost'] * (float)$item['qty_ordered'];
    }
}
