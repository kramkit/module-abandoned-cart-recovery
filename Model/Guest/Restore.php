<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Guest;

use KramKit\AbandonedCartRecovery\Model\{Binding, Storage};
use Magento\Quote\Api\CartRepositoryInterfaceFactory;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;

class Restore
{
    public function __construct(
        private readonly Records $records,
        private readonly Rebuild $rebuild,
        private readonly Storage $storage,
        private readonly Binding $binding,
        private readonly StoreManagerInterface $stores,
        private readonly \Magento\Quote\Model\QuoteIdMaskFactory $masks,
        private readonly \Magento\Quote\Model\ResourceModel\Quote\QuoteIdMask $maskResource,
        private readonly CartRepositoryInterfaceFactory $carts
    ) {
    }

    public function review(string $code, int $store, int $target, bool $headless = false): array
    {
        $id = $this->records->find($code, $store);
        return $this->prepare($id, $store, $code, $target, false, $headless)[0];
    }

    /** Both quotes are locked in ascending order. A stale review never consumes the grant. */
    public function apply(string $code, int $store, int $target, string $choice, string $proof, bool $headless = false): ?Quote
    {
        $id = $this->records->find($code, $store);
        return $this->storage->locked($id, function () use ($id, $store, $code, $target, $choice, $proof, $headless) {
            [$view, $accepted] = $this->prepare($id, $store, $code, $target, true, $headless);
            if (!hash_equals($view['proof'], $proof) || !in_array($choice, $view['choices'], true)) {
                throw new \DomainException();
            }
            $quote = null;
            if ($choice !== 'keep') {
                $repository = $this->carts->create();
                $quote = $choice === 'merge' ? $repository->getActive($target) : $this->rebuild->fresh($store);
                if ($quote->getCustomerId() || (int)$quote->getStoreId() !== $store) {
                    throw new \DomainException();
                }
                $this->rebuild->apply($quote, $accepted, $store);
                $repository->save($quote);
                if (!$quote->getId() || $quote->getHasError()) {
                    throw new \DomainException();
                }
                if ($headless) {
                    $mask = $this->masks->create();
                    $this->maskResource->load($mask, $quote->getId(), 'quote_id');
                    if (!$mask->getMaskedId()) {
                        $mask->setQuoteId($quote->getId());
                        $this->maskResource->save($mask);
                    }
                    $quote->setData('recovery_mask', $mask->getMaskedId());
                }
            }
            $this->records->update($id, ['grant_key' => null, 'status' => $choice === 'keep' ? 'kept' : 'restored']);
            return $quote;
        }, $target);
    }

    private function prepare(int $id, int $store, string $code, int $target, bool $lock, bool $headless): array
    {
        $row = $this->records->row($id, $lock);
        if (!$row || !in_array($row['status'], ['submitted', 'unknown', 'sending'], true)
            || (int)$row['store_id'] !== $store || !hash_equals((string)$row['grant_key'], hash('sha256', $code))
            || !$this->records->current($this->storage->cart($id), $row, true)) {
            throw new \DomainException();
        }
        $current = $target ? $this->storage->cart($target) : null;
        if ($target && (!$current || $current['customer_id'] || !$current['is_active']
            || $current['ordered'] || $current['is_multi_shipping'] || $current['reserved_order_id'] || $current['converted_at']
            || (int)$current['store_id'] !== $store)) {
            throw new \DomainException();
        }
        [$lines, $accepted] = $this->rebuild->inspect($this->records->lines($id), $store);
        $choices = ['keep'];
        if ($target !== $id && $accepted) {
            // A headless client can prepare an empty masked cart and retain its ID across a lost response.
            if ($target && ($headless || (int)$current['items_count'] > 0)) {
                $choices[] = 'merge';
            }
            $choices[] = 'replace';
        }
        $view = [
            'lines' => $lines, 'current_count' => (int)($current['items_count'] ?? 0),
            'currency' => $this->stores->getStore($store)->getCurrentCurrencyCode(),
            'same_cart' => $target === $id, 'choices' => $choices
        ];
        $view['proof'] = $this->binding->guest('review', [
            $store, $row['grant_key'], $view, $target, $target ? $this->records->fingerprint($target) : ''
        ]);
        return [$view, $accepted];
    }
}
