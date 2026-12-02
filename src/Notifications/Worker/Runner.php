<?php

declare(strict_types=1);

namespace App\Notifications\Worker;

use App\Notifications\NotifySettings;
use App\Notifications\Queue\RuntimeState;
use App\Notifications\Support\Clock;
use App\Support\Database;
use App\Support\Logger;

/**
 * Processes the alert queue without a long-running worker (Hostinger shared hosting has none):
 *  - right after a webhook is acknowledged (runOnce, see public/index.php "after" hook), and
 *  - from a cron job every minute (runFor), which handles retries, receipts and pruning.
 * Several runs may overlap; jobs are claimed with leases so none is processed twice.
 */
final class Runner
{
    public const LAST_CRON = 'last_cron_at';
    public const LAST_PRUNE = 'last_prune_at';
    private const CRON_LOCK = 'atlantic_notify_cron';

    private string $owner;

    public function __construct(
        private readonly FanOutProcessor $fanOut,
        private readonly DeliverySender $sender,
        private readonly ReceiptProcessor $receipts,
        private readonly Pruner $pruner,
        private readonly RuntimeState $state,
        private readonly Database $db,
        private readonly NotifySettings $settings,
        private readonly Clock $clock,
        private readonly Logger $logger,
        /** @var callable(int):void */
        private $sleep = null,
    ) {
        $this->owner = substr(gethostname() ?: 'host', 0, 24) . ':' . getmypid() . ':' . bin2hex(random_bytes(4));
        $this->sleep ??= static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /** @return array{events: int, deliveries: int, receipts: int} */
    public function runOnce(bool $withReceipts = true): array
    {
        $events = $this->fanOut->process($this->owner, $this->settings->batchSize);
        $deliveries = $this->sender->process($this->owner, $this->settings->batchSize);
        $receipts = $withReceipts ? $this->receipts->process() : 0;

        return ['events' => $events, 'deliveries' => $deliveries, 'receipts' => $receipts];
    }

    /**
     * Cron entry point: keep working for up to NOTIFY_CRON_MAX_SECONDS (default 50, so runs started
     * every minute do not pile up). Only one cron run works at a time (MySQL named lock).
     *
     * @return array{locked: bool, events: int, deliveries: int, receipts: int, pruned: ?array}
     */
    public function runFor(?int $maxSeconds = null): array
    {
        $total = ['locked' => false, 'events' => 0, 'deliveries' => 0, 'receipts' => 0, 'pruned' => null];
        if ((int) $this->db->value('SELECT GET_LOCK(?, 0)', [self::CRON_LOCK]) !== 1) {
            $total['locked'] = true;
            return $total;
        }
        try {
            $started = $this->clock->now();
            $limit = $maxSeconds ?? $this->settings->cronMaxSeconds;
            $this->state->set(self::LAST_CRON, (string) $started, $started);
            do {
                try {
                    $done = $this->runOnce();
                } catch (\Throwable $e) {
                    $this->logger->error('Notification run failed', ['type' => $e::class, 'detail' => $e->getMessage()]);
                    $done = ['events' => 0, 'deliveries' => 0, 'receipts' => 0];
                }
                foreach (['events', 'deliveries', 'receipts'] as $k) {
                    $total[$k] += $done[$k];
                }
                if (array_sum($done) === 0) {
                    if ($this->clock->now() - $started + 5 >= $limit) {
                        break;
                    }
                    ($this->sleep)(5);
                }
            } while ($this->clock->now() - $started < $limit);

            $lastPrune = $this->state->get(self::LAST_PRUNE);
            $now = $this->clock->now();
            if ($lastPrune === null || $now - $lastPrune['updated_at'] >= 3600) {
                $total['pruned'] = $this->pruner->prune();
                $this->state->set(self::LAST_PRUNE, (string) $now, $now);
            }
            $this->state->set(self::LAST_CRON, (string) $now, $now);
        } finally {
            $this->db->value('SELECT RELEASE_LOCK(?)', [self::CRON_LOCK]);
        }

        return $total;
    }

    public function owner(): string
    {
        return $this->owner;
    }
}
