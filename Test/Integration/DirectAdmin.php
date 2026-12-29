<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Block\Adminhtml\Config\{Readiness, VapidKeys};
use KramKit\AbandonedCartRecovery\Model\Channel\Settings;
use Magento\Config\Model\Config;
use Magento\Config\Model\Config\Structure;
use Magento\Framework\App\{Area, AreaList, Bootstrap, ResourceConnection, State};
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\Data\FormFactory;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use an empty disposable store with cron and consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));
$om->get(AreaList::class)->getArea(Area::AREA_ADMINHTML)->load(Area::PART_DESIGN);
$resources = $om->get(ResourceConnection::class);
$db = $resources->getConnection();
$table = $resources->getTableName('core_config_data');
$root = 'kramkit_cart_recovery';
$where = ['path LIKE ?' => $root . '/channel_%'];
if ($db->fetchOne($db->select()->from($table, 'COUNT(*)')->where('path LIKE ?', reset($where)))) {
    throw new RuntimeException('Use a store without channel configuration overrides.');
}
$storeId = (int)$om->get(StoreManagerInterface::class)->getDefaultStoreView()->getId();
$structure = $om->get(Structure::class);
$settings = $om->get(Settings::class);
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Failed Admin check ' . $label);
    }
    ++$checks;
};
$save = static function (array $values) use ($om, $root): void {
    $groups = [];
    foreach ($values as $group => $fields) {
        foreach ($fields as $field => $value) {
            $groups['channel_' . $group]['fields'][$field] = ['value' => $value];
        }
    }
    $om->create(Config::class)->setSection($root)->setGroups($groups)->save();
};
try {
    foreach (['sms' => ['twilio'], 'whatsapp' => ['whatsapp'], 'push' => ['firebase', 'webpush']] as $channel => $choices) {
        $field = $structure->getElement($root . '/channel_' . $channel . '/owner');
        $check(array_column($field->getOptions(), 'value') === ['off', ...$choices, 'relay', 'external'], $channel . ' choices');
        $check($settings->route($storeId, $channel) === null, 'off by default');
    }
    $secret = bin2hex(random_bytes(16));
    $save([
        'sms' => ['owner' => 'twilio', 'auth_token' => $secret, 'account_sid' => 'AC' . str_repeat('1', 32), 'from' => '+12025550112'],
        'whatsapp' => ['owner' => 'whatsapp', 'access_token' => $secret],
        'push' => ['owner' => 'webpush', 'vapid_keys' => 'generate', 'subject' => 'mailto:push@example.invalid', 'private_key' => $secret]
    ]);
    $push = $settings->route($storeId, 'push');
    $check($push && $push['provider'] === 'webpush', 'generate and decrypt VAPID inside Magento');
    $check(($settings->route($storeId, 'sms')['config']['auth_token'] ?? '') === $secret, 'encrypted provider secret round trip');
    $check($settings->route($storeId, 'whatsapp') === null, 'incomplete setup stays closed');
    $values = $db->fetchPairs($db->select()->from($table, ['path', 'value'])->where('path LIKE ?', reset($where)));
    $stored = implode(' ', $values);
    $check(!str_contains($stored, $secret) && !str_contains($stored, $push['config']['private_key']), 'no plaintext secrets in storage');
    $layout = $om->get(LayoutInterface::class);
    $form = $om->get(FormFactory::class)->create();
    $keys = $form->addField('vapid_keys', 'obscure', ['name' => 'vapid_keys', 'value' => json_encode($push['config'])]);
    $html = $layout->createBlock(VapidKeys::class)->render($keys);
    $check(str_contains($html, 'Keep current keys') && !str_contains($html, $push['config']['private_key']), 'no key in form');
    $status = $form->addField('readiness', 'label', ['label' => 'Readiness']);
    $html = $layout->createBlock(Readiness::class)->render($status);
    $check(str_contains($html, 'Configured (webpush)') && str_contains($html, 'Configured (twilio)')
        && str_contains($html, 'cartrecovery/campaign/resume') && str_contains($html, 'cartrecovery/campaign/unsubscribe')
        && !str_contains($html, '/key/') && !str_contains($html, $push['config']['private_key']) && !str_contains($html, $secret), 'local status and button prefixes');
    $save(['push' => ['vapid_keys' => '******'], 'sms' => ['auth_token' => '******']]);
    $check($settings->route($storeId, 'push')['route_key'] === $push['route_key']
        && $settings->route($storeId, 'sms')['config']['auth_token'] === $secret, 'masked values retained');
    $save(['push' => ['vapid_keys' => 'generate']]);
    $check($settings->route($storeId, 'push')['route_key'] !== $push['route_key'], 'explicit key replacement');
    echo "Direct provider Admin checks passed ($checks).\n";
} finally {
    $db->delete($table, $where);
    $om->get(ReinitableConfigInterface::class)->reinit();
}
