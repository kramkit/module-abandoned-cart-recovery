<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model;

class Requests
{
    public function __construct(
        private readonly Config $config,
        private readonly Storage $storage,
        private readonly Policy $policy,
        private readonly Binding $binding
    ) {
    }

    public function form(int $id, int $customer, int $store): ?array
    {
        if (!$id || !$customer || !$store || !$this->config->mode($store)) {
            return null;
        }
        return $this->offer($this->storage->cart($id), $this->storage->request($id), $customer, $store);
    }

    /** The server determines both the action and the cart. A stale tab cannot opt in to a different offer. */
    public function change(int $id, int $customer, int $store, string $signature): string
    {
        if (!$id || !$customer || !$store || $signature === '') {
            throw new \DomainException('Invalid reminder request.');
        }
        return $this->storage->locked($id, function ($cart, $request) use ($id, $customer, $store, $signature) {
            $offer = $this->offer($cart, $request, $customer, $store);
            if (!$offer || !hash_equals($offer['signature'], $signature)) {
                throw new \DomainException('This reminder option has changed.');
            }
            if ($offer['cancel']) {
                $this->storage->transition($id, 'pending', 'cancelled');
                return 'cancelled';
            }

            $now = time();
            $row = [
                'quote_id' => $id, 'customer_id' => $customer, 'store_id' => $store,
                'recipient_key' => $this->binding->recipient($cart), 'mode' => $offer['mode'],
                'delay_minutes' => $offer['delay'], 'requested_at' => gmdate('Y-m-d H:i:s', $now),
                'due_at' => gmdate('Y-m-d H:i:s', $now + $offer['delay'] * 60),
                'updated_at' => gmdate('Y-m-d H:i:s', $now), 'status' => 'pending'
            ];
            $this->storage->db()->insertOnDuplicate($this->storage->table(), $row);
            return $offer['mode'] === Config::PREVIEW ? 'preview' : 'requested';
        });
    }

    private function offer(?array $cart, ?array $request, int $customer, int $store): ?array
    {
        if (!$cart || (int)$cart['customer_id'] !== $customer || (int)$cart['store_id'] !== $store) {
            return null;
        }
        $cancel = $request && $request['status'] === 'pending';
        if ($cancel && ((int)$request['customer_id'] !== $customer || (int)$request['store_id'] !== $store)) {
            return null;
        }
        if (!$cancel && ($this->policy->exclusion($cart) || ($request
            && !in_array($request['status'], ['cancelled', 'preview', 'settings_changed', 'expired'], true)))) {
            return null;
        }
        $mode = $cancel ? (int)$request['mode'] : $this->config->mode($store);
        $delay = $cancel ? (int)$request['delay_minutes'] : $this->config->delayMinutes($store);
        if (!$mode || !$delay) {
            return null;
        }
        $signature = $this->binding->form(
            $cancel ? 'cancel' : 'request',
            $this->binding->recipient($cart),
            $mode,
            $delay,
            $request ? $request['status'] . ':' . $request['updated_at'] : ''
        );
        return compact('cancel', 'mode', 'delay', 'signature');
    }
}
