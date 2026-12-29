<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Campaign;

class Publication
{
    public function __construct(
        private readonly Repository $repo,
        private readonly Audience $audience,
        private readonly Mailer $mailer
    ) {
    }

    public function compare(int $storeId, int $id, int $revision): void
    {
        $campaign = $this->reviewable($storeId, $id, $revision);
        $summary = $this->audience->comparison($campaign, time());
        $this->repo->stamp($storeId, $id, $revision, ['audience_summary' => json_encode($summary, JSON_THROW_ON_ERROR)]);
    }

    public function test(int $storeId, int $id, int $revision, string $email): void
    {
        $campaign = $this->reviewable($storeId, $id, $revision);
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('Enter a valid seed inbox email address.');
        }
        $settings = $campaign['draft'];
        $emailSteps = array_filter($settings['steps'], static fn (array $step) => $step['channel'] === 'email');
        foreach ($emailSteps ?: [['template' => Rules::TEMPLATE, 'rule_id' => 0]] as $step) {
            $templates = [$step['template']];
            if (($step['template_b'] ?? '') !== '') {
                $templates[] = $step['template_b'];
            }
            foreach ($templates as $template) {
                $step['template'] = $template;
                $this->mailer->send($storeId, $email, $settings, $step, bin2hex(random_bytes(32)), bin2hex(random_bytes(32)),
                    $step['rule_id'] ? 'SEED-COUPON' : null, true, static fn () => true);
            }
        }
        $this->repo->stamp($storeId, $id, $revision, ['seed_at' => Repository::utc()]);
    }

    private function reviewable(int $storeId, int $id, int $revision): array
    {
        $campaign = $this->repo->get($id);
        if (!$campaign || (int)$campaign['store_id'] !== $storeId || (int)$campaign['revision'] !== $revision
            || $campaign['state'] === 'published'
        ) {
            throw new \DomainException('Reload the campaign and check its current revision.');
        }
        return $campaign;
    }
}
