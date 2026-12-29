<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Operations;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\App\RequestInterface;
use Magento\Store\Model\StoreManagerInterface;

class Filters
{
    public const PAGE_SIZE = 50;
    public const ROW_LIMIT = 500;
    public const MAX_DAYS = 31;
    public const SOURCES = ['account', 'guest', 'campaign', 'guest_series', 'handoff', 'relay'];
    public const STATUSES = [
        'account' => ['pending', 'sending', 'submitted', 'unknown', 'failed', 'blocked', 'preview',
            'cancelled', 'closed', 'missing', 'inactive', 'changed', 'checkout', 'empty', 'guest', 'account',
            'settings_changed', 'expired'],
        'guest' => ['verify', 'pending', 'sending', 'submitted', 'unknown', 'failed', 'closed', 'restored', 'kept'],
        'campaign' => ['pending', 'sending', 'complete', 'control', 'unknown', 'failed', 'suppressed',
            'revision', 'inactive', 'guest', 'empty', 'checkout', 'expired', 'account', 'permission', 'purchased',
            'newer_cart', 'requested_reminder', 'conditions', 'currency', 'channel'],
        'guest_series' => ['verify', 'pending', 'sending', 'complete', 'withdrawn', 'closed', 'failed', 'unknown',
            'restored', 'kept'],
        'handoff' => ['sending', 'submitted', 'relayed', 'unknown', 'failed', 'suppressed'],
        'relay' => ['queued', 'sending', 'submitted', 'delivered', 'unknown', 'dead', 'suppressed', 'bounced',
            'opted_out']
    ];

    public function __construct(private readonly StoreManagerInterface $stores)
    {
    }

    public function stores(): array
    {
        $result = [];
        foreach ($this->stores->getStores() as $store) {
            $result[(int)$store->getId()] = $store->getName() . ' (' . $store->getCode() . ')';
        }
        return $result;
    }

    public function read(RequestInterface $request, int $now, array $stores): array
    {
        $store = filter_var($request->getParam('store', array_key_first($stores)), FILTER_VALIDATE_INT);
        $source = $request->getParam('source', 'account');
        $status = $request->getParam('status', '');
        $from = $this->day($request->getParam('from', gmdate('Y-m-d', $now - 6 * 86400)));
        $to = $this->day($request->getParam('to', gmdate('Y-m-d', $now)));
        $page = filter_var($request->getParam('p', 1), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => intdiv(self::ROW_LIMIT, self::PAGE_SIZE)]
        ]);
        $source = in_array($source, self::SOURCES, true) ? $source : self::SOURCES[0];
        $status = in_array($status, self::STATUSES[$source], true) ? $status : '';

        return [
            'store' => $store && isset($stores[$store]) ? $store : null,
            'source' => $source,
            'status' => $status,
            'from' => $from !== null ? gmdate('Y-m-d', $from) : '',
            'to' => $to !== null ? gmdate('Y-m-d', $to) : '',
            'page' => $page ?: 1,
            'range' => $from !== null && $to !== null && $from <= $to && $to <= $now
                && $to - $from < self::MAX_DAYS * 86400 ? [$from, $to + 86400] : null
        ];
    }

    private function day(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/D', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d') === $value ? $date->getTimestamp() : null;
    }
}
