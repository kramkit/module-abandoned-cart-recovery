<?php
declare(strict_types=1);

use KramKit\AbandonedCartRecovery\Model\{Config, Storage};
use Magento\Checkout\Model\Session;
use Magento\Framework\App\{Area, AreaList, Bootstrap, RequestInterface, ResourceConnection, State};
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('REMINDER_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Run on an isolated test installation with background consumers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_FRONTEND));
$stores = $om->get(StoreManagerInterface::class);
$storeId = (int)$stores->getDefaultStoreView()->getId();
$stores->setCurrentStore($storeId);
if (!$om->get(Config::class)->guests($storeId)) {
    throw new RuntimeException('Enable guest reminders in the default view for this test.');
}
$om->get(AreaList::class)->getArea(Area::AREA_FRONTEND)->load(Area::PART_DESIGN);
$om->get(RequestInterface::class)->setRouteName('checkout')->setControllerName('index')->setActionName('index');
$storage = $om->get(Storage::class);
$db = $storage->db();
$quotes = $om->get(ResourceConnection::class)->getTableName('quote');
$session = $om->get(Session::class);
$original = $session->getQuoteId();
$db->insert($quotes, ['store_id' => $storeId, 'is_active' => 1, 'customer_is_guest' => 1,
    'items_count' => 1, 'items_qty' => 2]);
$id = (int)$db->lastInsertId($quotes);
try {
    $session->setQuoteId($id);
    $snapshot = $storage->cart($id);
    $layout = $om->get(PageFactory::class)->create()->getLayout();
    $block = $layout->getBlock('kramkit.checkout.reminder');
    if (!$block) {
        throw new RuntimeException('Missing checkout adapter.');
    }
    $html = $block->toHtml();
    if (!str_contains($html, 'checkout/cart') || !str_contains($html, 'Manage reminders')
        || str_contains($html, '<input') || str_contains($html, '<script')) {
        throw new RuntimeException('Expected a passive link to the cart without form inputs or collection scripts.');
    }
    $timings = [];
    for ($i = 0; $i < 100; ++$i) {
        $start = hrtime(true);
        $block->toHtml();
        $timings[] = (hrtime(true) - $start) / 1e6;
    }
    sort($timings);
    if ($snapshot !== $storage->cart($id) || $storage->request($id)) {
        throw new RuntimeException('Viewing checkout changed the quote or requested a reminder.');
    }
    $session->setQuoteId(null);
    if (trim($block->toHtml()) !== '') {
        throw new RuntimeException('Unexpected prompt for an empty session.');
    }
    printf("Passed 4 checkout checks. Warm link render median %.2f ms, p95 %.2f ms.\n", $timings[49], $timings[94]);
} finally {
    $session->setQuoteId($original);
    $db->delete($quotes, ['entity_id = ?' => $id]);
}
