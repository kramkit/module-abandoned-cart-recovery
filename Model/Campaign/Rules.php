<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

class Rules
{
    public const LIFETIME = 14 * 86400;
    public const CHANNELS = ['email', 'sms', 'whatsapp', 'push'];
    public const MAX_STEPS = 5;
    public const TEMPLATE = 'kramkit_acr_campaign_email';

    public function preset(bool $series = false): array
    {
        $preset = [
            'conditions' => $this->conditions([]),
            'identity' => 'general',
            'quiet_start' => '21:00',
            'quiet_end' => '08:00',
            'frequency_limit' => 2,
            'holdout_percent' => 0,
            'window_days' => 14,
            'steps' => [[
                'delay_minutes' => 120, 'next' => -1, 'otherwise' => -1, 'channel' => 'email',
                'template' => self::TEMPLATE, 'template_b' => '', 'rule_id' => 0, 'cost' => '0.0000',
                'conditions' => $this->conditions([]),
            ]],
        ];
        if ($series) {
            $preset['steps'][0]['next'] = 1;
            $preset['steps'][] = [
                'delay_minutes' => 1440, 'next' => -1, 'otherwise' => -1, 'channel' => 'email',
                'template' => 'kramkit_acr_campaign_followup', 'template_b' => '', 'rule_id' => 0, 'cost' => '0.0000',
                'conditions' => $this->conditions([]),
            ];
        }
        return $preset;
    }

    public function validate(array $input): array
    {
        $steps = $input['steps'] ?? null;
        if (!is_array($steps) || !array_is_list($steps) || count($steps) < 1 || count($steps) > self::MAX_STEPS) {
            throw new \DomainException('Choose between one and five steps.');
        }
        $result = [
            'conditions' => $this->conditions($input['conditions'] ?? []),
            'identity' => $this->identifier($input['identity'] ?? null),
            'quiet_start' => $this->clock($input['quiet_start'] ?? null),
            'quiet_end' => $this->clock($input['quiet_end'] ?? null),
            'frequency_limit' => $this->integer($input['frequency_limit'] ?? null, 1, 10),
            'holdout_percent' => $this->integer($input['holdout_percent'] ?? null, 0, 95),
            'window_days' => $this->integer($input['window_days'] ?? null, 1, 30),
            'steps' => [],
        ];
        foreach ($steps as $index => $step) {
            if (!is_array($step) || !in_array($step['channel'] ?? null, self::CHANNELS, true)) {
                throw new \DomainException('Use a supported delivery channel.');
            }
            $ruleId = $this->integer($step['rule_id'] ?? 0, 0, 2147483647);
            if ($ruleId && ($index === 0 || $step['channel'] !== 'email')) {
                throw new \DomainException('Coupons are available for later email steps.');
            }
            $template = $this->identifier($step['template'] ?? self::TEMPLATE);
            $alternative = $step['template_b'] ?? '';
            if ($alternative !== '') {
                $alternative = $this->identifier($alternative);
                if ($step['channel'] !== 'email' || $alternative === $template) {
                    throw new \DomainException('Choose two different templates for an email test.');
                }
            }
            $result['steps'][] = [
                'delay_minutes' => $this->integer($step['delay_minutes'] ?? null, 15, 10080),
                'next' => $this->target($step['next'] ?? null, $index, count($steps)),
                'otherwise' => $this->target($step['otherwise'] ?? null, $index, count($steps)),
                'channel' => $step['channel'],
                'template' => $template, 'template_b' => $alternative,
                'rule_id' => $ruleId,
                'cost' => $this->money($step['cost'] ?? '0'),
                'conditions' => $this->conditions($step['conditions'] ?? []),
            ];
        }
        $reachable = [0 => true];
        foreach ($result['steps'] as $index => $step) {
            if (!isset($reachable[$index])) {
                throw new \DomainException('Connect each step to an earlier step.');
            }
            $reachable[$step['next']] = $reachable[$step['otherwise']] = true;
        }
        return $result;
    }

    public function matches(array $conditions, array $quote): bool
    {
        foreach (['website', 'group', 'product', 'category'] as $kind) {
            if ($conditions[$kind] && !array_intersect($conditions[$kind], (array)$quote[$kind])) {
                return false;
            }
        }
        if ($conditions['currency'] !== '' && $conditions['currency'] !== $quote['quote_currency_code']) {
            return false;
        }
        return ($conditions['min_value'] === '' || (float)$quote['subtotal'] >= (float)$conditions['min_value'])
            && ($conditions['max_value'] === '' || (float)$quote['subtotal'] <= (float)$conditions['max_value'])
            && ($conditions['min_items'] === 0 || (float)$quote['items_qty'] >= $conditions['min_items']);
    }

    private function conditions(mixed $input): array
    {
        if (!is_array($input)) {
            throw new \DomainException('Use valid cart conditions.');
        }
        $result = [];
        foreach (['website', 'group', 'product', 'category'] as $kind) {
            $ids = $input[$kind] ?? [];
            if (is_string($ids)) {
                $ids = trim($ids) === '' ? [] : preg_split('/\s*,\s*/', trim($ids));
            }
            if (!is_array($ids) || count($ids) > 50) {
                throw new \DomainException('Use up to 50 comma-separated IDs per condition.');
            }
            $ids = array_unique(array_map(fn ($id) => $this->integer($id, 1, 2147483647), $ids));
            sort($ids, SORT_NUMERIC);
            $result[$kind] = $ids;
        }
        $currency = $input['currency'] ?? '';
        if (!is_string($currency) || !preg_match('/^(?:[A-Z]{3})?$/D', $currency)) {
            throw new \DomainException('Use a three-letter cart currency code.');
        }
        $result['currency'] = $currency;
        foreach (['min_value', 'max_value'] as $field) {
            $value = $input[$field] ?? '';
            $result[$field] = $value === '' ? '' : $this->money($value);
        }
        if (($result['min_value'] !== '' || $result['max_value'] !== '') && $currency === '') {
            throw new \DomainException('Select a currency for cart value conditions.');
        }
        if ($result['min_value'] !== '' && $result['max_value'] !== ''
            && (float)$result['min_value'] > (float)$result['max_value']
        ) {
            throw new \DomainException('The minimum cart value must be no higher than the maximum.');
        }
        $result['min_items'] = $this->integer($input['min_items'] ?? 0, 0, 10000);
        return $result;
    }

    private function integer(mixed $value, int $min, int $max): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^-?\d{1,10}$/D', (string)$value)
            || (int)$value < $min || (int)$value > $max
        ) {
            throw new \DomainException('A numeric campaign setting is outside its permitted range.');
        }
        return (int)$value;
    }

    private function target(mixed $value, int $index, int $count): int
    {
        $target = $this->integer($value, -1, $count - 1);
        if ($target !== -1 && $target <= $index) {
            throw new \DomainException('Branching can only go to a later step.');
        }
        return $target;
    }

    private function money(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value))
            || !preg_match('/^\d{1,7}(?:\.\d{1,4})?$/D', (string)$value)
        ) {
            throw new \DomainException('Use a non-negative amount with at most four decimal places.');
        }
        return number_format((float)$value, 4, '.', '');
    }

    private function identifier(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-zA-Z0-9_]{1,100}$/D', $value)) {
            throw new \DomainException('Use a valid email sender or template identifier.');
        }
        return $value;
    }

    private function clock(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $value)) {
            throw new \DomainException('Use a valid local time in HH:MM format.');
        }
        return $value;
    }
}
