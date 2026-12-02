<?php

declare(strict_types=1);

namespace App\Notifications\Worker;

use App\Notifications\Organizations\OrganizationRepository;
use App\Notifications\NotifySettings;
use App\Notifications\Devices\DeviceRepository;
use App\Notifications\Directory\DirectoryUnavailable;
use App\Notifications\Directory\EligibilityPolicy;
use App\Notifications\Directory\RecipientDirectory;
use App\Support\Logger;
use App\Notifications\Push\ExpoPushClient;
use App\Notifications\Push\ExpoResult;
use App\Notifications\Push\PushMessageBuilder;
use App\Notifications\Queue\DeliveryRepository;
use App\Notifications\Queue\ProviderIssueRepository;
use App\Notifications\Support\Clock;

/**
 * Sends due deliveries. Before every attempt (including retries) it re-checks that:
 * the installation is still active and still bound to the same user, the Expo project
 * is allowed, the alert is not stale, and the user is still eligible in that organization.
 * If eligibility cannot be verified the alert is held and finally suppressed, never sent blind.
 */
final class DeliverySender
{
    public function __construct(
        private readonly DeliveryRepository $deliveries,
        private readonly DeviceRepository $devices,
        private readonly ProviderIssueRepository $issues,
        private readonly RecipientDirectory $directory,
        private readonly OrganizationRepository $organizations,
        private readonly ExpoPushClient $expo,
        private readonly PushMessageBuilder $builder,
        private readonly NotifySettings $settings,
        private readonly Backoff $backoff,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    public function process(string $owner, int $limit): int
    {
        $now = $this->clock->now();
        $rows = $this->deliveries->claimDue($owner, $now, $this->settings->leaseSeconds, $limit);
        if ($rows === []) {
            return 0;
        }

        /** @var array<string, list<array{row: array<string, mixed>, message: array<string, mixed>}>> $byProject */
        $byProject = [];
        foreach ($rows as $row) {
            $message = $this->prepare($owner, $row, $now);
            if ($message !== null) {
                $byProject[(string) $row['expo_project_id']][] = ['row' => $row, 'message' => $message];
            }
        }

        foreach ($byProject as $projectId => $items) {
            foreach (array_chunk($items, ExpoPushClient::MAX_MESSAGES) as $chunk) {
                $this->sendChunk($owner, $projectId, $chunk);
            }
        }

        return count($rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null the Expo message, or null when the delivery was resolved without sending
     */
    private function prepare(string $owner, array $row, int $now): ?array
    {
        $id = (int) $row['id'];
        $suppress = function (string $reason) use ($id, $owner, $now): ?array {
            $this->deliveries->markTerminal($id, $owner, DeliveryRepository::SUPPRESSED, $reason, null, $now);

            return null;
        };

        if ($now - (int) $row['received_at'] > $this->settings->alertMaxAgeSeconds) {
            return $suppress('expired');
        }
        if ((int) $row['device_active'] !== 1) {
            return $suppress('device_inactive');
        }
        if ((string) $row['device_user_id'] !== (string) $row['whatomate_user_id']) {
            return $suppress('device_rebound');
        }
        if (!$this->settings->isProjectAllowed((string) $row['expo_project_id'])) {
            return $suppress('project_not_allowed');
        }
        $org = $this->organizations->byKey((string) $row['org_ref']);
        if ($org === null || $org->organizationId !== (string) $row['organization_id']) {
            return $suppress('organization_not_configured');
        }

        try {
            $snapshot = $this->directory->snapshot($org);
            $contactId = (string) $row['contact_id'];
            $eligible = EligibilityPolicy::canReceive(
                $snapshot->member((string) $row['whatomate_user_id']),
                fn (): array => $this->directory->contactOwners($org, $contactId)
            );
        } catch (DirectoryUnavailable $e) {
            $this->retryOrGiveUp($owner, $row, 'eligibility_unverified', $e->reason . ': ' . $e->getMessage(), null, DeliveryRepository::SUPPRESSED);

            return null;
        }
        if (!$eligible) {
            return $suppress('not_eligible');
        }

        $preview = [];
        if (is_string($row['preview_json'] ?? null)) {
            $decoded = json_decode($row['preview_json'], true);
            $preview = is_array($decoded) ? $decoded : [];
        }

        return $this->builder->build(
            pushToken: (string) $row['expo_push_token'],
            org: $org,
            contactId: (string) $row['contact_id'],
            messageId: (string) $row['message_id'],
            whatsappAccount: (string) $row['whatsapp_account'],
            eventPublicId: (string) $row['event_public_id'],
            preview: $preview,
            devicePreviewEnabled: (int) $row['preview_enabled'] === 1,
            maskPhoneNumbers: $snapshot->maskPhoneNumbers,
            recipientUserId: (string) $row['whatomate_user_id'],
        );
    }

    /** @param list<array{row: array<string, mixed>, message: array<string, mixed>}> $chunk */
    private function sendChunk(string $owner, string $projectId, array $chunk): void
    {
        $result = $this->expo->send(array_map(static fn (array $i): array => $i['message'], $chunk));
        $now = $this->clock->now();

        if ($result->kind === ExpoResult::OK) {
            foreach ($chunk as $index => $item) {
                $this->handleTicket($owner, $projectId, $item['row'], $result->items[$index] ?? null, $now);
            }

            return;
        }

        if ($result->credentialProblem) {
            $this->issues->record((string) $result->errorCode, $projectId, $result->errorMessage, $now);
            $this->logger->error('Expo rejected push credentials/access token', ['code' => $result->errorCode, 'expo_project_id' => $projectId]);
        }

        foreach ($chunk as $item) {
            $row = $item['row'];
            match ($result->kind) {
                ExpoResult::RETRYABLE => $this->retryOrGiveUp($owner, $row, (string) $result->errorCode, $result->errorMessage, $result->retryAfterSeconds, DeliveryRepository::FAILED),
                ExpoResult::UNCERTAIN => $this->handleUncertain($owner, $row, (string) $result->errorCode, $result->errorMessage),
                default => $this->deliveries->markTerminal((int) $row['id'], $owner, DeliveryRepository::FAILED, (string) $result->errorCode, $result->errorMessage, $now),
            };
        }
        $this->logger->warning('Expo send did not succeed', ['kind' => $result->kind, 'code' => $result->errorCode, 'deliveries_count' => count($chunk)]);
    }

    /** @param array<string, mixed> $row */
    private function handleTicket(string $owner, string $projectId, array $row, mixed $ticket, int $now): void
    {
        $id = (int) $row['id'];
        if (!is_array($ticket)) {
            $this->handleUncertain($owner, $row, 'missing_ticket', 'Expo returned no ticket for this message.');

            return;
        }
        if (($ticket['status'] ?? null) === 'ok' && is_string($ticket['id'] ?? null)) {
            $this->deliveries->markAccepted($id, $owner, $ticket['id'], $now, $now + $this->settings->receiptCheckDelaySeconds);

            return;
        }

        $code = is_array($ticket['details'] ?? null) && is_string($ticket['details']['error'] ?? null) ? $ticket['details']['error'] : 'UnknownTicketError';
        $message = is_string($ticket['message'] ?? null) ? $ticket['message'] : null;
        switch ($code) {
            case 'DeviceNotRegistered':
                $this->devices->deactivate((int) $row['device_id'], 'device_not_registered', $now);
                $this->deliveries->markTerminal($id, $owner, DeliveryRepository::FAILED, $code, null, $now);
                $this->logger->info('Push token no longer registered; installation deactivated', ['installation_id' => $row['installation_id']]);
                break;
            case 'MessageRateExceeded':
                $this->retryOrGiveUp($owner, $row, $code, $message, null, DeliveryRepository::FAILED);
                break;
            case 'InvalidCredentials':
            case 'MismatchSenderId':
                $this->issues->record($code, $projectId, $message, $now);
                $this->deliveries->markTerminal($id, $owner, DeliveryRepository::FAILED, $code, $message, $now);
                $this->logger->error('Push credential problem reported by Expo', ['code' => $code, 'expo_project_id' => $projectId]);
                break;
            default:
                $this->deliveries->markTerminal($id, $owner, DeliveryRepository::FAILED, $code, $message, $now);
        }
    }

    /**
     * The request may have reached Expo. Retrying can show a duplicate alert, so it is
     * allowed at most once (PUSH_RETRY_UNCERTAIN) and otherwise recorded as "unknown".
     *
     * @param array<string, mixed> $row
     */
    private function handleUncertain(string $owner, array $row, string $code, ?string $detail): void
    {
        $now = $this->clock->now();
        $alreadyUncertain = str_starts_with((string) ($row['error_code'] ?? ''), 'uncertain');
        if ($this->settings->retryUncertain && (int) $row['attempts'] < 2 && !$alreadyUncertain) {
            $this->deliveries->scheduleRetry((int) $row['id'], $owner, $now + $this->backoff->delaySeconds((int) $row['attempts']), 'uncertain_' . $code, $detail, $now);

            return;
        }
        $this->deliveries->markTerminal((int) $row['id'], $owner, DeliveryRepository::UNKNOWN, 'uncertain_' . $code, $detail, $now);
    }

    /** @param array<string, mixed> $row */
    private function retryOrGiveUp(string $owner, array $row, string $code, ?string $detail, ?int $retryAfter, string $finalState): void
    {
        $now = $this->clock->now();
        $attempts = (int) $row['attempts'];
        $next = $now + $this->backoff->delaySeconds($attempts, $retryAfter);
        $tooOld = $next - (int) $row['received_at'] > $this->settings->alertMaxAgeSeconds;
        if ($attempts >= $this->settings->maxAttempts || $tooOld) {
            $this->deliveries->markTerminal((int) $row['id'], $owner, $finalState, $code, $detail, $now);

            return;
        }
        $this->deliveries->scheduleRetry((int) $row['id'], $owner, $next, $code, $detail, $now);
    }
}
