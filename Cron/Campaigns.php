<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Cron;

use KramKit\AbandonedCartRecovery\Model\Campaign\{Audience, Processor, Queue, Repository};
use Psr\Log\LoggerInterface;

class Campaigns
{
    public function __construct(
        private readonly Repository $repo,
        private readonly Audience $audience,
        private readonly Queue $queue,
        private readonly Processor $processor,
        private readonly LoggerInterface $logger,
        private readonly \KramKit\AbandonedCartRecovery\Model\Config $config
    ) {
    }

    public function execute(): void
    {
        $start = hrtime(true);
        $limit = $this->config->batch();
        $now = time();
        foreach ($this->repo->published(8) as $campaign) {
            if (hrtime(true) - $start >= 10_000_000_000) {
                break;
            }
            $after = (int)$campaign['scan_after'];
            $ids = $this->audience->candidates((int)$campaign['store_id'], $after, 100, $now);
            foreach ($ids as $id) {
                try {
                    $this->queue->enroll($campaign, (int)$id, $now);
                } catch (\Throwable $error) {
                    $this->logger->error('Campaign enrollment failed.', ['type' => $error::class]);
                }
            }
            $this->repo->scan((int)$campaign['campaign_id'], (int)$campaign['revision'], $after,
                count($ids) === 100 ? (int)end($ids) : 0);
        }
        foreach ($this->queue->due($now, $limit) as $id) {
            if (hrtime(true) - $start >= 30_000_000_000) {
                break;
            }
            try {
                $this->processor->process((int)$id);
            } catch (\Throwable $error) {
                $this->logger->error('Campaign queue processing failed.', ['type' => $error::class]);
            }
        }
        $this->queue->sweep($now);
    }
}
