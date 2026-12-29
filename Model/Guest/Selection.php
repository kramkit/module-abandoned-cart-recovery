<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Guest;

/** Limit guest recovery to catalogue selections. Never transfer arbitrary buy-request data. */
class Selection
{
    public function read(array $item, array $options): array
    {
        $data = json_decode((string)$item['selection'], true, 16, JSON_THROW_ON_ERROR);
        $quantity = (float)$item['qty'];
        if (!is_array($data) || $quantity <= 0 || $quantity > 100000 || !is_finite($quantity)
            || !in_array($item['product_type'], ['simple', 'configurable', 'bundle', 'downloadable', 'virtual'], true)) {
            throw new \DomainException();
        }
        $request = ['qty' => $quantity, 'product' => (int)$item['product_id']];
        if (!empty($data['options'])) {
            if (!is_array($data['options'])) {
                throw new \DomainException();
            }
            foreach ($data['options'] as $option => $value) {
                if ($value === '' || $value === [] || $value === null) {
                    continue;
                }
                $option = $this->positiveId($option);
                if (!isset($options[$option])) {
                    throw new \DomainException();
                }
                $values = is_array($value) ? array_map($this->positiveId(...), array_values($value)) : [$this->positiveId($value)];
                if (array_diff($values, $options[$option])) {
                    throw new \DomainException();
                }
                $request['options'][$option] = is_array($value) ? $values : $values[0];
            }
        }
        if ($item['product_type'] === 'configurable') {
            $request['super_attribute'] = $this->map($data['super_attribute'] ?? null);
        }
        if ($item['product_type'] === 'bundle') {
            $request['bundle_option'] = $this->map($data['bundle_option'] ?? null, true);
            foreach ($data['bundle_option_qty'] ?? [] as $option => $value) {
                if (!is_numeric($value) || (float)$value <= 0 || (float)$value > 100000) {
                    throw new \DomainException();
                }
                $request['bundle_option_qty'][$this->positiveId($option)] = (float)$value;
            }
        }
        if ($item['product_type'] === 'downloadable' && !empty($data['links'])) {
            $request['links'] = array_map($this->positiveId(...), array_values($data['links']));
        }
        return $request;
    }

    private function map(mixed $values, bool $multiple = false): array
    {
        if (!is_array($values) || !$values) {
            throw new \DomainException();
        }
        $result = [];
        foreach ($values as $key => $value) {
            if ($value === '' || $value === []) {
                continue;
            }
            $result[$this->positiveId($key)] = $multiple && is_array($value)
                ? array_map($this->positiveId(...), array_values($value)) : $this->positiveId($value);
        }
        return $result ?: throw new \DomainException();
    }

    private function positiveId(mixed $id): int
    {
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$id)) {
            throw new \DomainException();
        }
        return (int)$id;
    }
}
