<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model;

class Policy
{
    public const LIFETIME = 14 * 86400;
    public const RETENTION = 30 * 86400;

    public function __construct(private readonly Binding $binding)
    {
    }

    public function exclusion(array $cart): ?string
    {
        if ($cart['claimed']) {
            return 'closed';
        }
        if (!(int)$cart['is_active'] || !(int)$cart['store_active']) {
            return 'inactive';
        }
        if ((int)$cart['ordered'] || !empty($cart['is_multi_shipping']) || $cart['converted_at'] || $cart['reserved_order_id']) {
            return 'checkout';
        }
        if ((int)$cart['items_count'] < 1 || (float)$cart['items_qty'] <= 0) {
            return 'empty';
        }
        if (!(int)$cart['customer_id'] || (int)$cart['customer_is_guest']) {
            return 'guest';
        }
        if (!(int)$cart['account_active'] || $cart['confirmation'] || !$cart['website_match']
            || !filter_var($cart['email'], FILTER_VALIDATE_EMAIL)
            || ($cart['customer_email'] && $cart['customer_email'] !== $cart['email'])
        ) {
            return 'account';
        }
        return null;
    }

    public function dueAt(array $cart, array $request): int
    {
        return max(
            strtotime($cart['updated_at'] . ' UTC'),
            strtotime($request['requested_at'] . ' UTC')
        ) + (int)$request['delay_minutes'] * 60;
    }

    /** One exclusive reason per cart, shared by the read-only report and the worker. */
    public function decision(?array $cart, ?array $request, int $mode, int $delay, int $now): string
    {
        if (!$cart) {
            return 'missing';
        }
        if ($reason = $this->exclusion($cart)) {
            return $reason;
        }
        if (!$request) {
            return 'no_request';
        }
        if ($request['status'] !== 'pending') {
            return 'closed';
        }
        if ((int)$request['store_id'] !== (int)$cart['store_id']
            || (int)$request['customer_id'] !== (int)$cart['customer_id']
            || (int)$request['quote_id'] !== (int)$cart['entity_id']
            || !hash_equals($request['recipient_key'], $this->binding->recipient($cart))
        ) {
            return 'changed';
        }
        if (!in_array($mode, [Config::PREVIEW, Config::LIVE], true)
            || (int)$request['mode'] !== $mode || !Config::validDelay($delay)
            || (int)$request['delay_minutes'] !== $delay
        ) {
            return 'settings_changed';
        }
        if (strtotime($request['requested_at'] . ' UTC') + self::LIFETIME <= $now) {
            return 'expired';
        }
        if ($this->dueAt($cart, $request) > $now) {
            return 'waiting';
        }
        return $mode === Config::PREVIEW ? 'preview' : 'ready';
    }
}
