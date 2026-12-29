<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Headless;

use KramKit\AbandonedCartRecovery\Model\Campaign\Permissions;
use KramKit\AbandonedCartRecovery\Model\Guest\{Records, Restore, Workflow};
use KramKit\AbandonedCartRecovery\Model\{Config, Requests, Storage};
use Magento\Framework\Exception\InputException;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Actions
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly MaskedQuoteIdToQuoteIdInterface $masks,
        private readonly CartRepositoryInterface $carts,
        private readonly Storage $storage,
        private readonly Config $config,
        private readonly Records $records,
        private readonly Workflow $workflow,
        private readonly Restore $restore,
        private readonly RemoteAddress $remote,
        private readonly Requests $requests,
        private readonly Permissions $permissions,
        private readonly LoggerInterface $logger
    ) {
    }

    public function run(int $customer, array $data): array
    {
        try {
            $store = (int)$this->stores->getStore()->getId();
            if (!$store || !$this->stores->getStore()->getIsActive()) {
                throw new \DomainException();
            }
            $operation = $data['operation'];
            $code = $data['code'] ?? '';
            $proof = $data['proof'] ?? '';
            $consent = ($data['consent'] ?? false) === true;
            if ($operation === 'stop') {
                $this->workflow->erase($code, $store);
                return ['status' => 'erased'];
            }
            if ($customer) {
                $id = (int)$this->carts->getActiveForCustomer($customer)->getId();
                if ($operation === 'service_options') {
                    $form = $this->requests->form($id, $customer, $store);
                    return $form ? ['status' => $form['cancel'] ? 'cancel' :
                        ($form['mode'] === Config::PREVIEW ? 'preview' : 'request'),
                        'proof' => $form['signature'], 'delay' => $form['delay']] : ['status' => 'unavailable'];
                }
                if ($operation === 'service_change'
                    && ($consent || ($this->requests->form($id, $customer, $store)['cancel'] ?? false))) {
                    return ['status' => $this->requests->change($id, $customer, $store, $proof)];
                }
                if ($operation === 'marketing_options') {
                    $form = $this->permissions->form($id, $customer, $store);
                    return $form ? ['status' => $form['operation'], 'permanent' => $form['permanent'],
                        'version' => $form['version'], 'proof' => $form['signature']] : ['status' => 'unavailable'];
                }
                if ($operation === 'withdraw' || ($operation === 'allow' && $consent)) {
                    return ['status' => $this->permissions->change($id, $customer, $store, $operation, $proof, 'headless')];
                }
                throw new \DomainException();
            }
            if ($operation === 'confirm') {
                $this->workflow->confirm($code, $store);
                return ['status' => 'confirmed'];
            }
            $mask = $data['cartId'] ?? '';
            $id = 0;
            if ($mask !== '') {
                if (!preg_match('/^[a-zA-Z0-9_-]{16,64}$/D', $mask)) {
                    throw new \DomainException();
                }
                $id = $this->masks->execute($mask);
                $cart = $this->storage->cart($id);
                if (!$cart || $cart['customer_id'] || (int)$cart['store_id'] !== $store || !$cart['is_active']) {
                    throw new \DomainException();
                }
            }
            if ($operation === 'guest_options') {
                if (!$id || !$this->config->guests($store) || !$this->records->validCart($cart, $store)) {
                    return ['status' => 'unavailable'];
                }
                return ['status' => $this->config->mode($store) === Config::LIVE ? 'request' : 'preview',
                    'delay' => $this->config->delayMinutes($store)];
            }
            if ($operation === 'request') {
                $this->workflow->request($id, $store, $data['email'] ?? '', (string)$this->remote->getRemoteAddress(),
                    $data['minutes'] ?? 0, $consent);
                return ['status' => 'received'];
            }
            if ($operation === 'cancel' && $id) {
                $this->workflow->cancel($id, $store);
                return ['status' => 'cancelled'];
            }
            if ($operation === 'review') {
                return ['status' => 'review'] + $this->restore->review($code, $store, $id, true);
            }
            if (in_array($operation, ['keep', 'merge', 'replace'], true)) {
                $quote = $this->restore->apply($code, $store, $id, $operation, $proof, true);
                return ['status' => $quote ? 'restored' : 'kept',
                    'cart_id' => $quote ? (string)$quote->getData('recovery_mask') : $mask];
            }
        } catch (\Throwable $error) {
            if (!$error instanceof \DomainException && !$error instanceof \Magento\Framework\Exception\NoSuchEntityException) {
                $this->logger->warning('Headless cart recovery failed.', ['type' => $error::class]);
            }
        }
        throw new InputException(__('This cart recovery action is unavailable. Refresh your cart and try again.'));
    }
}
