<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\GuestSeries;

use KramKit\AbandonedCartRecovery\Model\Campaign\Signatures;
use KramKit\AbandonedCartRecovery\Model\Channel\Settings as Channels;
use KramKit\AbandonedCartRecovery\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\{ScopeInterface, StoreManagerInterface};

class Settings
{
    public const PREFIX = 'kramkit_cart_recovery/guest_series/';
    public const CONSENT = '2026-01';
    public const STEPS = ['first', 'second', 'third', 'fourth'];

    public function __construct(
        private readonly ScopeConfigInterface $scope,
        private readonly Config $config,
        private readonly Channels $channels,
        private readonly Signatures $signatures,
        private readonly Templates $templates,
        private readonly ResourceConnection $resources,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /** Return no offer when configuration cannot be applied safely. */
    public function get(int $store): ?array
    {
        if ($store < 1 || $this->config->mode($store) !== Config::LIVE || !$this->channels->owns($store, 'email')
            || $this->read('enabled', $store) !== '1'
            || $this->scope->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, $store)
        ) {
            return null;
        }
        $delays = [];
        $templates = [];
        $omitted = false;
        foreach (self::STEPS as $index => $name) {
            $value = $this->read($name . '_delay', $store);
            if ($index > 0 && $value === '0') {
                $omitted = true;
                continue;
            }
            $delay = Config::validDelay($value);
            if (!$delay || $omitted) {
                return null;
            }
            $delays[] = $delay;
            $templates[] = $this->read($name . '_template', $store);
        }
        $revision = $this->templates->revision($templates);
        if ($revision === null) {
            return null;
        }
        $cap = $this->cap();
        $quietStart = $this->read('quiet_start', $store);
        $quietEnd = $this->read('quiet_end', $store);
        $timezone = (string)$this->scope->getValue('general/locale/timezone', ScopeInterface::SCOPE_STORE, $store);
        $locale = (string)$this->scope->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $store);
        if (!$cap || !$this->time($quietStart) || !$this->time($quietEnd) || $timezone === ''
            || array_sum($delays) >= 14 * 1440
        ) {
            return null;
        }
        return [
            'delays' => $delays, 'templates' => $templates, 'cap' => $cap,
            'quiet_start' => $quietStart, 'quiet_end' => $quietEnd,
            'key' => $this->signatures->sign('guest-series-settings', self::CONSENT, (string)$store,
                implode(',', $delays), (string)$cap, $quietStart, $quietEnd, $timezone, $locale,
                $this->config->identity($store), $this->revision($store) . $revision),
        ];
    }

    public function cap(): int
    {
        $value = (string)$this->scope->getValue(self::PREFIX . 'recipient_cap', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, '');
        return in_array($value, ['1', '2', '3', '4'], true) ? (int)$value : 0;
    }

    /** Bind permission to persisted scope revisions as well as their current effective values. */
    private function revision(int $store): string
    {
        $root = 'kramkit_cart_recovery/';
        $paths = [
            $root . 'general/mode', $root . 'general/identity', $root . 'relay/external_email',
            $root . 'campaign/skip_any_unavailable', 'system/smtp/disable', 'general/locale/timezone', 'general/locale/code',
        ];
        foreach (self::STEPS as $name) {
            $paths[] = self::PREFIX . $name . '_delay';
            $paths[] = self::PREFIX . $name . '_template';
        }
        foreach (['enabled', 'quiet_start', 'quiet_end', 'recipient_cap'] as $field) {
            $paths[] = self::PREFIX . $field;
        }
        $website = (int)$this->stores->getStore($store)->getWebsiteId();
        $db = $this->resources->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->resources->getTableName('core_config_data'), [
            'path', 'config_id', 'updated_at', 'scope',
        ])->where('path IN (?)', $paths)
            ->where("(scope = 'default' AND scope_id = 0) OR (scope = 'websites' AND scope_id = " . $website
                . ") OR (scope = 'stores' AND scope_id = " . $store . ')')
            ->order(['scope ASC', 'config_id ASC']));
        $effective = [];
        // Under alphabetical scope ordering, store precedes website. Keep the narrowest revision.
        foreach ($rows as $row) {
            if (!isset($effective[$row['path']]) || $row['scope'] === 'stores'
                || ($row['scope'] === 'websites' && $effective[$row['path']]['scope'] === 'default')
            ) {
                $effective[$row['path']] = $row;
            }
        }
        ksort($effective);
        return json_encode($effective, JSON_THROW_ON_ERROR);
    }

    private function read(string $field, int $store): string
    {
        return trim((string)$this->scope->getValue(self::PREFIX . $field, ScopeInterface::SCOPE_STORE, $store));
    }

    private function time(string $value): bool
    {
        return (bool)preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/D', $value);
    }
}
