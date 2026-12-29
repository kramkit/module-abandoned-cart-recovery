<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\GuestSeries;

use KramKit\AbandonedCartRecovery\Model\Campaign\Repository;
use Magento\Framework\DB\Sql\Expression;

class Frequency
{
    private const WEEK = 7 * 86400;

    public function __construct(
        private readonly Repository $campaign,
        private readonly Settings $settings
    ) {
    }

    /** Call under the marketing recipient lock when claiming an outbound contact. */
    public function next(int $now, string $key, bool $guest = false): int
    {
        $db = $this->campaign->db();
        $cap = (int)$db->fetchOne($db->select()->from($this->campaign->table('campaign'), 'MIN(recipient_cap)')
            ->where('state = ?', 'published'));
        $cutoff = Repository::utc($now - self::WEEK);
        $guestClaims = $db->fetchCol($db->select()->from($this->campaign->native(Records::CONTACT), 'claimed_at')
            ->where('recipient_key = ?', $key)->where('claimed_at > ?', $cutoff)->order('claimed_at DESC')->limit(count(Settings::STEPS)));
        if ($guest || $guestClaims) {
            $guestCap = $this->settings->cap() ?: 1;
            $cap = $cap > 0 ? min($cap, $guestCap) : $guestCap;
        }
        if ($cap < 1) {
            return $now;
        }
        $contactTime = "IF(status = 'submitted', updated_at, claimed_at)";
        $campaignClaims = $db->fetchCol($db->select()->from($this->campaign->table('delivery'), [
            'contacted_at' => new Expression($contactTime),
        ])->where('recipient_key = ?', $key)->where('claimed_at > ?', Repository::utc($now - self::WEEK - 3 * 86400))
            ->where($contactTime . ' > ?', $cutoff)->order('contacted_at DESC')->limit($cap));
        $claims = array_merge($campaignClaims, $guestClaims);
        rsort($claims, SORT_STRING);
        return count($claims) < $cap ? $now : strtotime($claims[$cap - 1] . ' UTC') + self::WEEK;
    }
}
