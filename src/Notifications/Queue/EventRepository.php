<?php

declare(strict_types=1);

namespace App\Notifications\Queue;

use App\Notifications\Organizations\Organization;
use App\Notifications\Support\Uuid;
use App\Notifications\Webhook\IncomingMessage;
use App\Support\Database;
use PDOException;

final class EventRepository
{
    public const PENDING = 'pending';
    public const FANNED_OUT = 'fanned_out';
    public const EXPIRED = 'expired';
    public const IGNORED = 'ignored';
    public const FAILED = 'failed';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Durably store a verified incoming-message event. Returns null if the same
     * organization/account/message was already stored (a webhook retry).
     */
    public function enqueue(Organization $org, IncomingMessage $message, int $now): ?int
    {
        try {
            return $this->db->insert(
                'INSERT INTO notify_events (public_id, org_ref, organization_id, event_type, dedupe_key, message_id, contact_id, whatsapp_account,
                    message_type, preview_json, occurred_at, received_at, state, attempts, next_attempt_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)',
                [
                    Uuid::v4(), $org->id, $org->organizationId, 'message.incoming', $message->dedupeKey($org->organizationId),
                    $message->messageId, $message->contactId, $message->whatsappAccount, $message->messageType,
                    json_encode($message->previewFields(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                    $message->occurredAt, $now, self::PENDING, $now,
                ]
            );
        } catch (PDOException $e) {
            if (Database::isDuplicateKey($e)) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Claim due pending events for this run. MySQL/MariaDB 10.4 have no SKIP LOCKED, so the claim is a
     * single UPDATE … ORDER BY … LIMIT that stamps a unique lease owner; InnoDB row locks make it atomic,
     * and a second process only sees rows whose lease is empty or expired.
     *
     * @return list<array<string, mixed>>
     */
    public function claimDue(string $owner, int $now, int $leaseSeconds, int $limit): array
    {
        $until = $now + $leaseSeconds;
        $this->db->run(
            'UPDATE notify_events SET lease_owner = ?, lease_until = ?, attempts = attempts + 1
             WHERE state = ? AND next_attempt_at <= ? AND (lease_until IS NULL OR lease_until < ?)
             ORDER BY next_attempt_at, id LIMIT ' . max(1, $limit),
            [$owner, $until, self::PENDING, $now, $now]
        );
        return $this->db->all(
            'SELECT * FROM notify_events WHERE lease_owner = ? AND lease_until = ? AND state = ? ORDER BY id',
            [$owner, $until, self::PENDING]
        );
    }

    public function complete(int $id, string $owner, string $state, int $now, ?int $recipients = null, ?string $error = null): void
    {
        $this->db->run(
            'UPDATE notify_events SET state = ?, recipients = ?, last_error = ?, processed_at = ?, lease_owner = NULL, lease_until = NULL
             WHERE id = ? AND lease_owner = ?',
            [$state, $recipients, $error === null ? null : substr($error, 0, 255), $now, $id, $owner]
        );
    }

    public function retryLater(int $id, string $owner, int $nextAttemptAt, string $error): void
    {
        $this->db->run(
            'UPDATE notify_events SET next_attempt_at = ?, last_error = ?, lease_owner = NULL, lease_until = NULL WHERE id = ? AND lease_owner = ?',
            [$nextAttemptAt, substr($error, 0, 255), $id, $owner]
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM notify_events WHERE id = ?', [$id]);
    }

    /** @return array<string, int> */
    public function countsByState(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT state, COUNT(*) AS n FROM notify_events GROUP BY state') as $row) {
            $out[(string) $row['state']] = (int) $row['n'];
        }
        return $out;
    }

    /**
     * Recent events with per-state delivery counts, for the admin Deliveries page. No message text.
     *
     * @return array{rows: list<array<string,mixed>>, total: int}
     */
    public function recent(?int $orgRef, string $state, int $limit, int $offset): array
    {
        $where = ['1=1'];
        $params = [];
        if ($orgRef !== null) {
            $where[] = 'e.org_ref = ?';
            $params[] = $orgRef;
        }
        if ($state !== '') {
            $where[] = 'e.state = ?';
            $params[] = $state;
        }
        $sqlWhere = implode(' AND ', $where);
        $total = (int) $this->db->value("SELECT COUNT(*) FROM notify_events e WHERE {$sqlWhere}", $params);
        $rows = $this->db->all(
            "SELECT e.id, e.public_id, e.org_ref, o.name AS org_name, e.whatsapp_account, e.message_type, e.received_at, e.state, e.attempts,
                    e.recipients, e.last_error, e.processed_at,
                    SUM(d.state IN ('accepted_expo','accepted_platform')) AS n_accepted,
                    SUM(d.state = 'accepted_platform') AS n_platform,
                    SUM(d.state IN ('queued','retry')) AS n_waiting,
                    SUM(d.state = 'failed') AS n_failed,
                    SUM(d.state = 'suppressed') AS n_suppressed,
                    SUM(d.state = 'unknown') AS n_unknown,
                    COUNT(d.id) AS n_total
             FROM notify_events e
             JOIN notify_organizations o ON o.id = e.org_ref
             LEFT JOIN notify_deliveries d ON d.event_id = e.id
             WHERE {$sqlWhere}
             GROUP BY e.id ORDER BY e.received_at DESC, e.id DESC LIMIT ? OFFSET ?",
            array_merge($params, [$limit, $offset])
        );
        return ['rows' => $rows, 'total' => $total];
    }
}
