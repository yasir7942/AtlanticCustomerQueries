<?php

declare(strict_types=1);

namespace App\Notifications\Queue;

use App\Support\Database;
use PDOException;

/**
 * One row per (event, installation).
 *
 * States:
 *   queued            waiting for its first send attempt
 *   retry             a temporary error happened; next_attempt_at is in the future
 *   accepted_expo     Expo returned an "ok" ticket (Expo has the message)
 *   accepted_platform the receipt says FCM/APNs accepted it (still not proof a person saw it)
 *   failed            permanent error (invalid token, credentials, too big, attempts exhausted)
 *   suppressed        not sent because eligibility/registration no longer holds or could not be verified
 *   unknown           the provider outcome could not be determined (uncertain response or missing receipt)
 */
final class DeliveryRepository
{
    public const QUEUED = 'queued';
    public const RETRY = 'retry';
    public const ACCEPTED_EXPO = 'accepted_expo';
    public const ACCEPTED_PLATFORM = 'accepted_platform';
    public const FAILED = 'failed';
    public const SUPPRESSED = 'suppressed';
    public const UNKNOWN = 'unknown';

    public const STATES = [self::QUEUED, self::RETRY, self::ACCEPTED_EXPO, self::ACCEPTED_PLATFORM, self::FAILED, self::SUPPRESSED, self::UNKNOWN];

    public function __construct(private readonly Database $db)
    {
    }

    public function create(int $eventId, int $deviceId, string $userId, int $now): ?int
    {
        try {
            return $this->db->insert(
                'INSERT INTO notify_deliveries (event_id, device_id, whatomate_user_id, state, attempts, next_attempt_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 0, ?, ?, ?)',
                [$eventId, $deviceId, $userId, self::QUEUED, $now, $now, $now]
            );
        } catch (PDOException $e) {
            if (Database::isDuplicateKey($e)) {
                return null;
            }
            throw $e;
        }
    }

    /** @return list<array<string, mixed>> delivery rows joined with their device and event */
    public function claimDue(string $owner, int $now, int $leaseSeconds, int $limit): array
    {
        $until = $now + $leaseSeconds;
        $this->db->run(
            "UPDATE notify_deliveries SET lease_owner = ?, lease_until = ?, attempts = attempts + 1, updated_at = ?
             WHERE state IN ('queued', 'retry') AND next_attempt_at <= ? AND (lease_until IS NULL OR lease_until < ?)
             ORDER BY next_attempt_at, id LIMIT " . max(1, $limit),
            [$owner, $until, $now, $now, $now]
        );

        return $this->db->all(
            "SELECT d.id, d.event_id, d.device_id, d.whatomate_user_id, d.state, d.attempts, d.error_code,
                    v.installation_id, v.whatomate_user_id AS device_user_id, v.platform, v.expo_push_token, v.expo_project_id,
                    v.preview_enabled, v.active AS device_active,
                    e.public_id AS event_public_id, e.org_ref, e.organization_id, e.message_id, e.contact_id, e.whatsapp_account,
                    e.message_type, e.preview_json, e.received_at
             FROM notify_deliveries d
             JOIN notify_devices v ON v.id = d.device_id
             JOIN notify_events e ON e.id = d.event_id
             WHERE d.lease_owner = ? AND d.lease_until = ? AND d.state IN ('queued', 'retry')
             ORDER BY d.id",
            [$owner, $until]
        );
    }

    public function markAccepted(int $id, string $owner, string $ticketId, int $now, int $receiptCheckAt): void
    {
        $this->db->run(
            'UPDATE notify_deliveries SET state = ?, expo_ticket_id = ?, sent_at = ?, updated_at = ?, receipt_next_check_at = ?,
                error_code = NULL, error_detail = NULL, lease_owner = NULL, lease_until = NULL
             WHERE id = ? AND lease_owner = ?',
            [self::ACCEPTED_EXPO, substr($ticketId, 0, 64), $now, $now, $receiptCheckAt, $id, $owner]
        );
    }

    public function markTerminal(int $id, ?string $owner, string $state, ?string $code, ?string $detail, int $now): void
    {
        $sql = 'UPDATE notify_deliveries SET state = ?, error_code = ?, error_detail = ?, updated_at = ?,
                    lease_owner = NULL, lease_until = NULL, receipt_next_check_at = NULL
                WHERE id = ?';
        $params = [$state, $code === null ? null : substr($code, 0, 64), $detail === null ? null : substr($detail, 0, 255), $now, $id];
        if ($owner !== null) {
            $sql .= ' AND lease_owner = ?';
            $params[] = $owner;
        }
        $this->db->run($sql, $params);
    }

    public function scheduleRetry(int $id, string $owner, int $nextAttemptAt, string $code, ?string $detail, int $now): void
    {
        $this->db->run(
            'UPDATE notify_deliveries SET state = ?, next_attempt_at = ?, error_code = ?, error_detail = ?, updated_at = ?, lease_owner = NULL, lease_until = NULL
             WHERE id = ? AND lease_owner = ?',
            [self::RETRY, $nextAttemptAt, substr($code, 0, 64), $detail === null ? null : substr($detail, 0, 255), $now, $id, $owner]
        );
    }

    /**
     * Deliveries whose Expo receipt is due. Claiming pushes receipt_next_check_at forward so
     * concurrent runs do not fetch the same receipts.
     *
     * @return list<array<string, mixed>>
     */
    public function claimReceiptsDue(int $now, int $recheckSeconds, int $limit): array
    {
        $rows = $this->db->all(
            'SELECT d.id, d.device_id, d.expo_ticket_id, d.sent_at, v.expo_project_id
             FROM notify_deliveries d JOIN notify_devices v ON v.id = d.device_id
             WHERE d.state = ? AND d.receipt_next_check_at IS NOT NULL AND d.receipt_next_check_at <= ?
             ORDER BY d.receipt_next_check_at, d.id LIMIT ' . max(1, min(1000, $limit)),
            [self::ACCEPTED_EXPO, $now]
        );
        $claimed = [];
        foreach ($rows as $row) {
            $stmt = $this->db->run(
                'UPDATE notify_deliveries SET receipt_next_check_at = ? WHERE id = ? AND state = ? AND receipt_next_check_at <= ?',
                [$now + $recheckSeconds, (int) $row['id'], self::ACCEPTED_EXPO, $now]
            );
            if ($stmt->rowCount() === 1) {
                $claimed[] = $row;
            }
        }
        return $claimed;
    }

    public function markPlatformAccepted(int $id, int $now): void
    {
        $this->db->run(
            'UPDATE notify_deliveries SET state = ?, receipt_checked_at = ?, receipt_next_check_at = NULL, updated_at = ? WHERE id = ? AND state = ?',
            [self::ACCEPTED_PLATFORM, $now, $now, $id, self::ACCEPTED_EXPO]
        );
    }

    public function markReceiptFailed(int $id, string $state, string $code, ?string $detail, int $now): void
    {
        $this->db->run(
            'UPDATE notify_deliveries SET state = ?, error_code = ?, error_detail = ?, receipt_checked_at = ?, receipt_next_check_at = NULL, updated_at = ?
             WHERE id = ? AND state = ?',
            [$state, substr($code, 0, 64), $detail === null ? null : substr($detail, 0, 255), $now, $now, $id, self::ACCEPTED_EXPO]
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM notify_deliveries WHERE id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> */
    public function forEvent(int $eventId): array
    {
        return $this->db->all(
            'SELECT d.*, v.installation_id, v.whatomate_user_name, v.whatomate_user_email, v.device_label, v.platform
             FROM notify_deliveries d JOIN notify_devices v ON v.id = d.device_id WHERE d.event_id = ? ORDER BY d.id',
            [$eventId]
        );
    }

    /** @return array<string, mixed>|null */
    public function latestForDevice(int $deviceId): ?array
    {
        return $this->db->one('SELECT state, error_code, created_at, sent_at, updated_at FROM notify_deliveries WHERE device_id = ? ORDER BY id DESC LIMIT 1', [$deviceId]);
    }

    /** @return array<string, int> */
    public function countsByState(?int $sinceTs = null): array
    {
        $out = [];
        $rows = $sinceTs === null
            ? $this->db->all('SELECT state, COUNT(*) AS n FROM notify_deliveries GROUP BY state')
            : $this->db->all('SELECT state, COUNT(*) AS n FROM notify_deliveries WHERE created_at >= ? GROUP BY state', [$sinceTs]);
        foreach ($rows as $row) {
            $out[(string) $row['state']] = (int) $row['n'];
        }
        return $out;
    }

    /** @return array<string, int> error code => count for the last $sinceSeconds */
    public function recentErrors(int $now, int $sinceSeconds): array
    {
        $out = [];
        foreach ($this->db->all(
            'SELECT error_code, COUNT(*) AS n FROM notify_deliveries WHERE error_code IS NOT NULL AND updated_at >= ? GROUP BY error_code ORDER BY n DESC',
            [$now - $sinceSeconds]
        ) as $row) {
            $out[(string) $row['error_code']] = (int) $row['n'];
        }
        return $out;
    }

    /** Oldest delivery that is due but not yet sent, in seconds (0 when none). */
    public function backlogSeconds(int $now): int
    {
        $oldest = $this->db->value("SELECT MIN(created_at) FROM notify_deliveries WHERE state IN ('queued', 'retry') AND next_attempt_at <= ?", [$now]);
        return $oldest === null ? 0 : max(0, $now - (int) $oldest);
    }
}
