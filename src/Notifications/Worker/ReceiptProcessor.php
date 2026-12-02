<?php

declare(strict_types=1);

namespace App\Notifications\Worker;

use App\Notifications\NotifySettings;
use App\Notifications\Devices\DeviceRepository;
use App\Support\Logger;
use App\Notifications\Push\ExpoPushClient;
use App\Notifications\Push\ExpoResult;
use App\Notifications\Queue\DeliveryRepository;
use App\Notifications\Queue\ProviderIssueRepository;
use App\Notifications\Support\Clock;

/**
 * Fetches Expo push receipts for accepted tickets. "ok" means FCM/APNs accepted the
 * notification; it does not prove that the device displayed it or that anyone saw it.
 */
final class ReceiptProcessor
{
    private const RECHECK_SECONDS = 600;

    public function __construct(
        private readonly DeliveryRepository $deliveries,
        private readonly DeviceRepository $devices,
        private readonly ProviderIssueRepository $issues,
        private readonly ExpoPushClient $expo,
        private readonly NotifySettings $settings,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    public function process(int $limit = ExpoPushClient::MAX_RECEIPT_IDS): int
    {
        $now = $this->clock->now();
        $rows = $this->deliveries->claimReceiptsDue($now, self::RECHECK_SECONDS, $limit);
        if ($rows === []) {
            return 0;
        }
        $byTicket = [];
        foreach ($rows as $row) {
            $byTicket[(string) $row['expo_ticket_id']] = $row;
        }

        $result = $this->expo->receipts(array_keys($byTicket));
        if ($result->kind !== ExpoResult::OK) {
            if ($result->credentialProblem) {
                $this->issues->record((string) $result->errorCode, 'receipts', $result->errorMessage, $now);
            }
            $this->logger->warning('Expo receipts request failed; will retry', ['kind' => $result->kind, 'code' => $result->errorCode]);

            return count($rows);
        }

        foreach ($byTicket as $ticketId => $row) {
            $id = (int) $row['id'];
            $receipt = $result->items[$ticketId] ?? null;
            if (!is_array($receipt)) {
                if ((int) $row['sent_at'] < $now - $this->settings->receiptGiveUpHours * 3600) {
                    $this->deliveries->markReceiptFailed($id, DeliveryRepository::UNKNOWN, 'receipt_unavailable', null, $now);
                }
                continue; // not ready yet; claimReceiptsDue already pushed the next check forward
            }
            if (($receipt['status'] ?? null) === 'ok') {
                $this->deliveries->markPlatformAccepted($id, $now);
                continue;
            }

            $code = is_array($receipt['details'] ?? null) && is_string($receipt['details']['error'] ?? null) ? $receipt['details']['error'] : 'UnknownReceiptError';
            $message = is_string($receipt['message'] ?? null) ? $receipt['message'] : null;
            $this->deliveries->markReceiptFailed($id, DeliveryRepository::FAILED, $code, $message, $now);
            if ($code === 'DeviceNotRegistered') {
                $this->devices->deactivate((int) $row['device_id'], 'device_not_registered', $now);
            } elseif (ExpoPushClient::isCredentialCode($code)) {
                $this->issues->record($code, (string) $row['expo_project_id'], $message, $now);
                $this->logger->error('Push credential problem reported in receipt', ['code' => $code, 'expo_project_id' => $row['expo_project_id']]);
            }
        }

        return count($rows);
    }
}
