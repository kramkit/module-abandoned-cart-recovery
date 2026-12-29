<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\ViewModel\Campaign;

use KramKit\AbandonedCartRecovery\Model\Campaign\Permissions;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

class Unsubscribe implements ArgumentInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly StoreManagerInterface $stores,
        private readonly Permissions $permissions
    ) {
    }

    public function token(): ?string
    {
        $token = $this->request->getParam('token');
        return is_string($token) && $this->permissions->knownToken((int)$this->stores->getStore()->getId(), $token)
            ? $token : null;
    }
}
