<?php

declare(strict_types=1);

namespace App\Notifications\Devices;

use App\Support\Database;

/**
 * Unread state of ONE phone, kept apart from Whatomate's (web) read state.
 *
 * An unread message is an incoming-message event (notify_events) that
 *   - arrived after the phone first registered,
 *   - is newer than the phone's "mark all chats as read" baseline, and
 *   - is newer than the last time that chat was opened on this phone: by queue id, and also by
 *     Whatomate's timestamp, so a webhook that lands after the chat was opened is not unread.
 * Fetching or syncing never marks anything read; only markContactRead() / markAllRead() do.
 */
final class MobileReadRepository
{
    /** Whatomate's webhook timestamp is a moment after the message time the phone saw (and is cut to seconds). */
    public const SEEN_GRACE_SECONDS = 3;

    public function __construct(private readonly Database $db)
    {
    }

    /** Unread is only meaningful for organizations whose webhook feeds notify_events. */
    public function isTracked(string $organizationId): bool
    {
        return (int) $this->db->value("SELECT COUNT(*) FROM notify_organizations WHERE whatomate_org_id = ? AND status = 'active'", [$organizationId]) > 0;
    }

    /**
     * @return array<string, int> unread count per contact id (only contacts with unread > 0)
     */
    public function counts(string $installationId, string $organizationId, int $deviceCreatedAt): array
    {
        $rows = $this->db->all(
            "SELECT e.contact_id, COUNT(*) AS n
             FROM notify_events e
             LEFT JOIN notify_mobile_reads c ON c.installation_id = ? AND c.organization_id = e.organization_id AND c.contact_id = e.contact_id
             LEFT JOIN notify_mobile_reads b ON b.installation_id = ? AND b.organization_id = '' AND b.contact_id = ''
             WHERE e.organization_id = ? AND e.event_type = 'message.incoming' AND e.received_at >= ?
               AND e.id > COALESCE(b.read_through_id, 0)
               AND e.id > COALESCE(c.read_through_id, 0)
               AND (e.occurred_at IS NULL OR e.occurred_at > COALESCE(c.read_through_at, 0))
             GROUP BY e.contact_id",
            [$installationId, $installationId, $organizationId, $deviceCreatedAt]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[strtolower((string) $r['contact_id'])] = (int) $r['n'];
        }
        return $out;
    }

    /**
     * The chat was opened and its messages shown on this phone. Everything stored up to now is read,
     * plus anything Whatomate stamped no later than the newest message the phone showed ($seenAt).
     */
    public function markContactRead(string $installationId, string $organizationId, string $contactId, ?int $seenAt, int $now): void
    {
        $max = (int) $this->db->value('SELECT COALESCE(MAX(id), 0) FROM notify_events WHERE organization_id = ? AND contact_id = ?', [$organizationId, $contactId]);
        // Never further than a few minutes ahead of this server's clock, whatever the phone sends.
        $at = $seenAt === null ? 0 : min($seenAt + self::SEEN_GRACE_SECONDS, $now + 300);
        $this->upsert($installationId, $organizationId, $contactId, $max, $at, $now);
    }

    /** Settings > Mark all chats as read: every event up to now, in every organization. */
    public function markAllRead(string $installationId, int $now): void
    {
        $max = (int) $this->db->value('SELECT COALESCE(MAX(id), 0) FROM notify_events');
        $this->upsert($installationId, '', '', $max, 0, $now);
    }

    /** Rows of installations that no longer exist (deleted by an admin or the pruner). */
    public function pruneOrphans(): int
    {
        return $this->db->run(
            'DELETE r FROM notify_mobile_reads r LEFT JOIN notify_devices d ON d.installation_id = r.installation_id WHERE d.id IS NULL'
        )->rowCount();
    }

    private function upsert(string $installationId, string $organizationId, string $contactId, int $readThrough, int $readThroughAt, int $now): void
    {
        // GREATEST: a late or repeated request can never move a cursor backwards.
        $this->db->run(
            'INSERT INTO notify_mobile_reads (installation_id, organization_id, contact_id, read_through_id, read_through_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE read_through_id = GREATEST(read_through_id, VALUES(read_through_id)),
                                     read_through_at = GREATEST(read_through_at, VALUES(read_through_at)),
                                     updated_at = VALUES(updated_at)',
            [$installationId, $organizationId, $contactId, $readThrough, $readThroughAt, $now]
        );
    }
}
