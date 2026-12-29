<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Controller\Channel\{Change, Notifications};
use KramKit\AbandonedCartRecovery\Model\Channel\{Enrollment, Gateway, OptionalModules, Registry, Settings};
use KramKit\AbandonedCartRecovery\Model\Channel\Direct\WebPush;
use KramKit\AbandonedCartRecovery\ViewModel\Channel\Preferences;
use Magento\Customer\Model\Session;
use Magento\Framework\App\{Area, AreaList, Bootstrap, MutableScopeConfig, RequestInterface, ResourceConnection, ResponseInterface, State};
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\{ScopeInterface, StoreManagerInterface};

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable store with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_FRONTEND));
$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$id = (int)$store->getId();
$om->get(StoreManagerInterface::class)->setCurrentStore($id);
$registry = $om->get(Registry::class);
$db = $registry->db();
$table = $om->get(ResourceConnection::class)->getTableName('customer_entity');
foreach ([$table, $registry->table('quota'), $registry->table('job')] as $empty) {
    if ($db->fetchOne($db->select()->from($empty, 'COUNT(*)'))) {
        throw new RuntimeException('Use a fresh store without customers or channel activity.');
    }
}
$checks = 0;
$check = static function (bool $ok, string $name) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Failed storefront check ' . $name);
    }
    ++$checks;
};
$keys = WebPush::generateKeys();
$scope = $om->get(MutableScopeConfig::class);
foreach (['owner' => 'webpush', 'subject' => 'mailto:push@example.invalid', 'vapid_keys' => json_encode($keys)] as $field => $value) {
    $scope->setValue('kramkit_cart_recovery/channel_push/' . $field, $value, ScopeInterface::SCOPE_STORE, $id);
}
$settings = new Settings($scope);
$optional = $om->create(OptionalModules::class, compact('settings'));
$gateway = $om->create(Gateway::class, compact('settings', 'optional'));
$enrollment = $om->create(Enrollment::class, compact('settings', 'optional', 'gateway'));
$session = $om->get(Session::class);
$customer = 0;
try {
    $db->insert($table, ['email' => 'notifications@example.invalid', 'website_id' => $store->getWebsiteId(),
        'store_id' => $id, 'firstname' => 'María', 'lastname' => 'Chen']);
    $customer = (int)$db->lastInsertId($table);
    $request = $om->get(RequestInterface::class);
    $request->setRouteName('cartrecovery')->setControllerName('channel')->setActionName('index');
    $om->get(AreaList::class)->getArea(Area::AREA_FRONTEND)->load(Area::PART_DESIGN);
    $page = $om->get(PageFactory::class)->create();
    $block = $page->getLayout()->getBlock('kramkit.recovery.channel.preferences');
    $block->setViewModel($om->create(Preferences::class, compact('enrollment')));
    $check(!str_contains($block->toHtml(), $keys['public_key']), 'no guest enrollment form');
    $session->setCustomerId($customer);
    $html = $block->toHtml();
    $check(str_contains($html, 'data-recovery-push') && str_contains($html, 'name="form_key"')
        && str_contains($html, $keys['public_key']) && !str_contains($html, $keys['private_key'])
        && str_contains($html, 'cartrecovery/channel/notifications/site/' . $id . '/')
        && !str_contains($html, 'checked='), 'scoped worker URL, public key only and unchecked choice');
    $request->setMethod('POST')->setActionName('change')->setParam('operation', 'request')->setParam('channel', 'push')
        ->setParam('form_key', $om->get(FormKey::class)->getFormKey())->setParam('destination', json_encode([
            'endpoint' => 'https://fcm.googleapis.com/wp/fixture', 'keys' => [
                'p256dh' => WebPush::generateKeys()['public_key'],
                'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')
            ]
        ]));
    $change = $om->create(Change::class, compact('enrollment'));
    $change->execute();
    $check(!$registry->permission($id, $customer, 'push'), 'explicit permission required');
    $request->setParam('permission', '1');
    $change->execute();
    $check($registry->permission($id, $customer, 'push')['status'] === 'pending'
        && str_contains($block->toHtml(), 'Verify destination'), 'registered browser pending challenge');
    $request->setParam('operation', 'revoke');
    $change->execute();
    $check(!$registry->permission($id, $customer, 'push') && !$registry->due(1), 'withdrawal cancels pending dispatch');
    $response = $om->get(ResponseInterface::class);
    $om->get(Notifications::class)->execute()->renderResult($response);
    $check(str_contains($response->getHeader('Content-Type')->getFieldValue(), 'application/javascript')
        && str_contains($response->getBody(), "addEventListener('push'")
        && !str_contains($response->getBody(), $keys['private_key']), 'standalone notification worker response');
    echo "Browser push storefront checks passed ($checks).\n";
} finally {
    $session->setCustomerId(null);
    $db->delete($registry->table('quota'));
    if ($customer) {
        $db->delete($table, ['entity_id = ?' => $customer]);
    }
}
