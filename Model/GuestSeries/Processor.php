<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\GuestSeries;

use KramKit\AbandonedCartRecovery\Model\Campaign\{QuietHours, Repository};
use KramKit\AbandonedCartRecovery\Model\Catalog\Cart;
use KramKit\AbandonedCartRecovery\Model\Storage;
use Psr\Log\LoggerInterface;

class Processor
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Records $records,
        private readonly Eligibility $eligible,
        private readonly Cart $catalog,
        private readonly Storage $storage,
        private readonly QuietHours $quiet,
        private readonly Frequency $frequency,
        private readonly Mailer $mailer,
        private readonly LoggerInterface $logger
    ) {
    }

    public function deliver(int $id): void
    {
        $old = $this->records->row($id);
        if (!$old || $old['status'] !== 'pending' || !$old['verified_at'] || $old['due_at'] > Repository::utc()) {
            return;
        }
        $store = (int)$old['store_id'];
        $code = $this->records->returnCode($old);
        $claimed = false;
        try {
            $summary = $this->catalog->summary($id, $store, true);
            $email = $this->eligible->address($old);
            if (!$this->attempt($old, $email, $code, $summary, false)) {
                return;
            }
            $settings = $this->settings->get($store);
            if (!$settings || !hash_equals($old['policy_key'], $settings['key'])) {
                return;
            }
            $allow = function () use ($old, $email, $code, &$claimed): bool {
                return $claimed = $this->attempt($old, $email, $code, null, true);
            };
            $sent = $this->mailer->send($old, $email, $code, $summary, $allow, $settings['templates'][(int)$old['step']]);
            if ($sent) {
                $this->finish($old);
            }
        } catch (\Throwable $error) {
            $this->records->locked($id, $old['email_key'], $old['recipient_key'],
                function (?array $cart, ?array $row) use ($id, $old, $claimed): void {
                    if ($this->same($row, $old, $claimed ? 'sending' : 'pending')) {
                        $this->records->close($id, $claimed ? 'unknown' : 'failed');
                    }
                });
            $this->logger->error('Guest cart marketing handoff failed.', ['type' => $error::class, 'released' => $claimed]);
        }
    }

    private function attempt(array $old, ?string $email, string $code, ?array $summary, bool $claim): bool
    {
        $id = (int)$old['quote_id'];
        return $this->records->locked($id, $old['email_key'], $old['recipient_key'],
            function (?array $cart, ?array $row, bool $blocked) use ($id, $old, $email, $code, $summary, $claim): bool {
                $now = time();
                if (!$this->same($row, $old, 'pending') || $row['due_at'] > Repository::utc($now)) {
                    return false;
                }
                $store = (int)$row['store_id'];
                $settings = $this->settings->get($store);
                if ($blocked || !$email || !$settings || !$this->eligible->current($cart, $row, $email, $summary)) {
                    $this->records->close($id, 'closed');
                    return false;
                }
                $due = max(
                    strtotime($cart['updated_at'] . ' UTC') + $settings['delays'][(int)$row['step']] * 60,
                    $this->quiet->next($now, $store, $settings),
                    $this->frequency->next($now, $row['recipient_key'], true)
                );
                if ($due > $now) {
                    if (Repository::utc($due) >= $row['expires_at']) {
                        $this->records->close($id, 'closed');
                    } else {
                        $this->records->update($id, ['due_at' => Repository::utc($due)]);
                    }
                    return false;
                }
                if ($claim) {
                    $this->storage->db()->insert($this->records->table(Records::CONTACT), [
                        'quote_id' => $id, 'step' => $row['step'], 'recipient_key' => $row['recipient_key'],
                        'claimed_at' => Repository::utc($now),
                    ]);
                    $this->records->update($id, [
                        'status' => 'sending', 'due_at' => Repository::utc($now),
                        'grant_key' => hash('sha256', $code),
                    ]);
                }
                return true;
            });
    }

    private function finish(array $old): void
    {
        $id = (int)$old['quote_id'];
        $this->records->locked($id, $old['email_key'], $old['recipient_key'],
            function (?array $cart, ?array $row, bool $blocked) use ($id, $old): void {
                if (!$this->same($row, $old, 'sending')) {
                    return;
                }
                $settings = $this->settings->get((int)$row['store_id']);
                if ($blocked || !$settings || !hash_equals($row['policy_key'], $settings['key'])) {
                    $this->records->close($id, 'closed');
                    return;
                }
                $step = (int)$row['step'] + 1;
                $delay = $settings['delays'][$step] ?? null;
                $due = $delay ? Repository::utc(time() + $delay * 60) : null;
                if ($due && $due < $row['expires_at']) {
                    $this->records->update($id, ['status' => 'pending', 'step' => $step, 'due_at' => $due]);
                } else {
                    $this->records->update($id, ['status' => 'complete', 'due_at' => null]);
                }
            });
    }

    private function same(?array $row, array $old, string $status): bool
    {
        return $row && $row['status'] === $status && $row['step'] === $old['step']
            && $row['recipient_key'] === $old['recipient_key'] && $row['requested_at'] === $old['requested_at'];
    }
}
