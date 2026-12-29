<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Controller\Cart\{Change, Resume};
use KramKit\AbandonedCartRecovery\Model\{Config, Storage};
use Magento\Checkout\Model\Session as Checkout;
use Magento\Customer\Model\Session as Customer;
use Magento\Framework\App\{Area, Bootstrap, RequestInterface, ResourceConnection, ResponseInterface, State};
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable Magento store with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_FRONTEND));
$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$storeId = (int)$store->getId();
$om->get(StoreManagerInterface::class)->setCurrentStore($storeId);
$resources = $om->get(ResourceConnection::class);
$storage = $om->get(Storage::class);
$db = $storage->db();
$customerTable = $resources->getTableName('customer_entity');
$quoteTable = $resources->getTableName('quote');
if ($om->get(Config::class)->mode($storeId) !== Config::PREVIEW
    || $db->fetchOne($db->select()->from($customerTable, 'COUNT(*)'))
    || $db->fetchOne($db->select()->from($quoteTable, 'COUNT(*)'))
) {
    throw new RuntimeException('Use a fresh store in preview mode.');
}
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$request = $om->get(RequestInterface::class);
$customer = $om->get(Customer::class);
$checkout = $om->get(Checkout::class);
$customerId = $quoteId = null;
try {
    $request->setRouteName('cartrecovery')->setControllerName('cart')->setActionName('resume');
    $resume = $om->get(Resume::class);
    $check($resume->execute() === null && $om->get(ResponseInterface::class)->isRedirect(), 'login required');
    $db->insert($customerTable, ['email' => 'shopper@example.invalid', 'website_id' => $store->getWebsiteId(),
        'store_id' => $storeId, 'firstname' => 'María', 'lastname' => 'Chen']);
    $customerId = (int)$db->lastInsertId($customerTable);
    $db->insert($quoteTable, ['store_id' => $storeId, 'customer_id' => $customerId,
        'customer_email' => 'shopper@example.invalid', 'items_count' => 1, 'items_qty' => 1]);
    $quoteId = (int)$db->lastInsertId($quoteTable);
    $om->get(Magento\Framework\App\AreaList::class)->getArea(Area::AREA_FRONTEND)->load(Area::PART_DESIGN);
    $request->setRouteName('checkout')->setActionName('index');
    $layout = $om->get(PageFactory::class)->create()->getLayout();
    $block = $layout->getBlock('kramkit.cart.reminder');
    $check($block && trim($block->toHtml()) === '', 'no prompt to guests');
    $customer->setCustomerId($customerId);
    $checkout->setQuoteId($quoteId);
    $check($resume->execute() instanceof Redirect, 'account can return to cart');
    $html = $block->toHtml();
    $check(str_contains($html, 'Preview reminder') && str_contains($html, 'name="form_key"')
        && str_contains($html, 'cartrecovery/cart/change'), 'cart layout and form');
    $check((bool)preg_match('/name="signature" value="([a-f0-9]{64})"/', $html, $match), 'form signature');
    $change = $om->get(Change::class);
    $request->setActionName('change')->setMethod('POST')->setParam('signature', $match[1]);
    $request->setParam('form_key', 'invalid');
    $change->execute();
    $check(!$storage->request($quoteId), 'invalid form key rejected');
    $request->setParam('form_key', $om->get(FormKey::class)->getFormKey());
    $change->execute();
    $check($storage->request($quoteId)['status'] === 'pending', 'preview scheduled through controller');
    $cancel = $block->toHtml();
    $check(str_contains($cancel, 'Cancel reminder')
        && preg_match('/name="signature" value="([a-f0-9]{64})"/', $cancel, $match), 'cancel action displayed');
    $request->setParam('signature', $match[1]);
    $change->execute();
    $check($storage->request($quoteId)['status'] === 'cancelled', 'withdrawal through controller');
    echo "Passed $checks storefront checks.\n";
} finally {
    $checkout->setQuoteId(null);
    $customer->setCustomerId(null);
    if ($quoteId) {
        $db->delete($quoteTable, ['entity_id = ?' => $quoteId]);
    }
    if ($customerId) {
        $db->delete($customerTable, ['entity_id = ?' => $customerId]);
    }
}
