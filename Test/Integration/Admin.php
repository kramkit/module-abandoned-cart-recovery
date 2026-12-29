<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Controller\Adminhtml\Report\Index;
use KramKit\AbandonedCartRecovery\Cron\Process;
use KramKit\AbandonedCartRecovery\ViewModel\Dashboard;
use Magento\Backend\Model\Menu\Config as MenuConfig;
use Magento\Config\Model\Config\Structure;
use Magento\Cron\Model\ConfigInterface;
use Magento\Framework\Acl\Builder;
use Magento\Framework\App\{Area, AreaList, Bootstrap, State};
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\LayoutInterface;

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run only on a disposable Magento installation.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));
$om->get(AreaList::class)->getArea(Area::AREA_ADMINHTML)->load(Area::PART_DESIGN);
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Failed check ' . $label);
    }
    ++$checks;
};
$structure = $om->get(Structure::class);
$group = 'kramkit_cart_recovery/general/';
$check(array_column($structure->getElement($group . 'mode')->getOptions(), 'value') === [0, 1, 2], 'mode options');
$check(in_array('general', array_column($structure->getElement($group . 'identity')->getOptions(), 'value'), true), 'sender');
$options = $structure->getElement($group . 'template')->getOptions();
$check($options[0]['value'] === 'kramkit_cart_recovery_general_template', 'email template');
$guestGroup = 'kramkit_cart_recovery/guest_series/';
foreach (\KramKit\AbandonedCartRecovery\Model\GuestSeries\Settings::STEPS as $step) {
    $options = $structure->getElement($guestGroup . $step . '_template')->getOptions();
    $check(array_slice(array_column($options, 'value'), 0, 2) === [
        'kramkit_acr_series_first', 'kramkit_acr_series_followup',
    ], 'guest marketing email choices for ' . $step);
}
$optional = $structure->getElement($guestGroup . 'fourth_delay')->getBackendModel();
foreach (['0', '15', '10080'] as $valid) {
    $optional->setValue($valid)->beforeSave();
    $check((string)$optional->getValue() === $valid, 'optional delay ' . $valid);
}
foreach (['14', '10081', '1.5'] as $invalid) {
    try {
        $optional->setValue($invalid)->beforeSave();
        $check(false, 'invalid optional delay accepted');
    } catch (LocalizedException) {
        $check(true, 'invalid optional delay rejected');
    }
}
$delay = $structure->getElement($group . 'delay_minutes')->getBackendModel();
try {
    $delay->setValue('14')->beforeSave();
    $check(false, 'invalid delay accepted');
} catch (LocalizedException) {
    $check(true, 'invalid delay rejected');
}
$acl = $om->get(Builder::class)->getAcl();
$check($acl->hasResource(Index::ADMIN_RESOURCE)
    && $acl->hasResource('KramKit_AbandonedCartRecovery::config'), 'separate ACL resources');
$menu = $om->get(MenuConfig::class)->getMenu()->get(Index::ADMIN_RESOURCE);
$check($menu && str_contains($menu->getAction(), 'kramkit_recovery/report/index'), 'report menu');
$job = $om->get(ConfigInterface::class)->getJobs()['default']['kramkit_cart_recovery_process'];
$check($job['instance'] === Process::class && $job['schedule'] === '* * * * *', 'registered cron job');
$block = $om->get(LayoutInterface::class)->createBlock(Template::class)
    ->setTemplate('KramKit_AbandonedCartRecovery::report.phtml')->setViewModel($om->get(Dashboard::class));
$html = $block->toHtml();
$check(str_contains($html, 'Which carts qualify?') && str_contains($html, 'Reminder requests')
    && str_contains($html, '60 minutes (configured)') && str_contains($html, '1440 minutes')
    && str_contains($html, 'No active carts.'), 'empty report renders without customer data');
foreach ([
    'campaigns' => ['campaign/index', \KramKit\AbandonedCartRecovery\ViewModel\Campaign\Admin::class],
    'channels' => ['channel/dispatches', \KramKit\AbandonedCartRecovery\ViewModel\Channel\Dispatches::class],
    'economics' => ['economics/dashboard', \KramKit\AbandonedCartRecovery\ViewModel\Economics\Dashboard::class]
] as $permission => [$path, $model]) {
    $resource = 'KramKit_AbandonedCartRecovery::' . $permission;
    $check($acl->hasResource($resource) && $om->get(MenuConfig::class)->getMenu()->get($resource), $permission . ' ACL');
    $page = $om->get(LayoutInterface::class)->createBlock(Template::class)
        ->setTemplate('KramKit_AbandonedCartRecovery::' . $path . '.phtml')->setViewModel($om->get($model));
    $check(strlen(trim($page->toHtml())) > 80, $permission . ' admin page renders');
}
echo "Passed $checks Admin checks.\n";
