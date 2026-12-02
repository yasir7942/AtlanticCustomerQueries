<?php

declare(strict_types=1);

namespace App\Notifications\Worker;

use App\Notifications\Devices\DeviceRepository;
use App\Notifications\Directory\DirectoryUnavailable;
use App\Notifications\Directory\EligibilityPolicy;
use App\Notifications\Directory\RecipientDirectory;
use App\Notifications\NotifySettings;
use App\Notifications\Organizations\OrganizationRepository;
use App\Notifications\Queue\DeliveryRepository;
use App\Notifications\Queue\EventRepository;
use App\Notifications\Support\Clock;
use App\Support\Logger;

/**
 * Turns one verified webhook event into one delivery per eligible, active installation.
 * Eligibility comes from the directory (current Whatomate membership + role), not the phone.
 */
final class FanOutProcessor
{
    public function __construct(
        private readonly EventRepository $events,
        private readonly DeliveryRepository $deliveries,
        private readonly DeviceRepository $devices,
        private readonly RecipientDirectory $directory,
        private readonly OrganizationRepository $organizations,
        private readonly NotifySettings $settings,
        private readonly Backoff $backoff,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    public function process(string $owner, int $limit): int
    {
        $now = $this->clock->now();
        $claimed = $this->events->claimDue($owner, $now, $this->settings->leaseSeconds, $limit);
        foreach ($claimed as $event) {
            $this->processOne($owner, $event);
        }

        return count($claimed);
    }

    /** @param array<string, mixed> $event */
    private function processOne(string $owner, array $event): void
    {
        $id = (int) $event['id'];
        $now = $this->clock->now();
        $org = $this->organizations->byKey((string) $event['org_ref']);
        if ($org === null || $org->organizationId !== (string) $event['organization_id']) {
            $this->events->complete($id, $owner, EventRepository::IGNORED, $now, 0, 'organization_not_configured');

            return;
        }
        if ($now - (int) $event['received_at'] > $this->settings->alertMaxAgeSeconds) {
            $this->events->complete($id, $owner, EventRepository::EXPIRED, $now, 0, 'too_old');

            return;
        }

        try {
            $snapshot = $this->directory->snapshot($org);
            $contactId = (string) $event['contact_id'];
            $userIds = EligibilityPolicy::eligibleUserIds($snapshot, fn (): array => $this->directory->contactOwners($org, $contactId));
        } catch (DirectoryUnavailable $e) {
            $attempts = (int) $event['attempts'];
            if ($attempts >= $this->settings->maxAttempts) {
                $this->events->complete($id, $owner, EventRepository::FAILED, $now, 0, 'eligibility_unverified: ' . $e->reason);
                $this->logger->error('Alert suppressed: eligibility could not be verified', ['event_id' => $event['public_id'], 'org' => $org->key(), 'reason' => $e->reason, 'detail' => $e->getMessage()]);

                return;
            }
            $this->events->retryLater($id, $owner, $now + $this->backoff->delaySeconds($attempts), 'directory_unavailable: ' . $e->reason);
            $this->logger->warning('Whatomate directory unavailable; alert fan-out will retry', ['event_id' => $event['public_id'], 'org' => $org->key(), 'reason' => $e->reason, 'detail' => $e->getMessage()]);

            return;
        }

        $devices = $this->devices->activeForUsers($userIds, $this->settings->expoAllowedProjectIds);
        $created = 0;
        foreach ($devices as $device) {
            if ($this->deliveries->create($id, (int) $device['id'], (string) $device['whatomate_user_id'], $now) !== null) {
                $created++;
            }
        }
        $this->events->complete($id, $owner, EventRepository::FANNED_OUT, $now, $created);
        $this->logger->info('Notification event fanned out', [
            'event_id' => $event['public_id'],
            'org' => $org->key(),
            'eligible_users_count' => count($userIds),
            'deliveries_count' => $created,
        ]);
    }
}
