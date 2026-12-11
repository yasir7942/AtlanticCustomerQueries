<?php

declare(strict_types=1);

namespace App\WatomateReport;

use App\Support\Database;

/**
 * Writes Whatomate data into the wr_* tables. Every write is an upsert keyed on Whatomate's own ids,
 * so repeated syncs, overlapping cron runs and webhook retries never create duplicate rows.
 */
final class ReportStore
{
    private const BATCH = 200;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<mixed> $c one item of GET /api/campaigns
     * @return array{id: int, needs_recipients: bool, signature: string}|null
     */
    public function upsertCampaign(int $orgRef, array $c, string $now): ?array
    {
        $campaignId = Values::uuid($c['id'] ?? null);
        if ($campaignId === null) {
            return null;
        }
        $started = Values::utc($c['started_at'] ?? null);
        $scheduled = Values::utc($c['scheduled_at'] ?? null);
        $created = Values::utc($c['created_at'] ?? null);
        $date = $started ?? $scheduled ?? $created ?? $now;
        $status = Values::str($c['status'] ?? '', 20);
        $counts = [Values::int($c['total_recipients'] ?? 0), Values::int($c['sent_count'] ?? 0), Values::int($c['delivered_count'] ?? 0), Values::int($c['read_count'] ?? 0), Values::int($c['failed_count'] ?? 0)];
        $this->db->run(
            'INSERT INTO wr_campaigns (org_ref, campaign_id, name, whatsapp_account, template_id, template_name, status, total_recipients, sent_count,
                 delivered_count, read_count, failed_count, scheduled_at, started_at, completed_at, wa_created_at, wa_updated_at, campaign_date, removed_in_whatomate, synced_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)
             ON DUPLICATE KEY UPDATE name = VALUES(name), whatsapp_account = VALUES(whatsapp_account), template_id = VALUES(template_id),
                 template_name = IF(VALUES(template_name) = \'\', template_name, VALUES(template_name)), status = VALUES(status),
                 total_recipients = VALUES(total_recipients), sent_count = VALUES(sent_count), delivered_count = VALUES(delivered_count),
                 read_count = VALUES(read_count), failed_count = VALUES(failed_count), scheduled_at = VALUES(scheduled_at), started_at = VALUES(started_at),
                 completed_at = VALUES(completed_at), wa_created_at = VALUES(wa_created_at), wa_updated_at = VALUES(wa_updated_at),
                 campaign_date = VALUES(campaign_date), removed_in_whatomate = 0, synced_at = VALUES(synced_at)',
            [$orgRef, $campaignId, Values::str($c['name'] ?? '', 255) ?: 'Untitled campaign', Values::str($c['whatsapp_account'] ?? '', 100),
                Values::uuid($c['template_id'] ?? null), Values::str($c['template_name'] ?? '', 255), $status, ...$counts,
                ...[$scheduled, $started, Values::utc($c['completed_at'] ?? null), $created, Values::utc($c['updated_at'] ?? null), $date, $now]]
        );
        $row = $this->db->one('SELECT id, recipients_synced_at, recipients_signature FROM wr_campaigns WHERE org_ref = ? AND campaign_id = ?', [$orgRef, $campaignId]);
        if ($row === null) {
            return null;
        }
        $signature = $status . '|' . implode('|', $counts);
        $hasSends = $status !== 'draft' && ($counts[1] + $counts[2] + $counts[3] + $counts[4]) > 0;
        $stale = $row['recipients_synced_at'] === null || $row['recipients_signature'] !== $signature;
        // Safety net: re-read recent campaigns every 6 hours even when Whatomate's counters did not move.
        $recent = $started !== null && strtotime($started . ' UTC') > strtotime($now . ' UTC') - 7 * 86400;
        $old = $row['recipients_synced_at'] !== null && strtotime($row['recipients_synced_at'] . ' UTC') < strtotime($now . ' UTC') - 6 * 3600;

        return ['id' => (int) $row['id'], 'needs_recipients' => $hasSends && ($stale || ($recent && $old)), 'signature' => $signature];
    }

    /** @param list<array<mixed>> $recipients items of GET /api/campaigns/{id}/recipients */
    public function upsertRecipients(int $orgRef, int $campaignRef, array $recipients, string $now): int
    {
        $rows = [];
        foreach ($recipients as $r) {
            $id = Values::uuid($r['id'] ?? null);
            if ($id === null) {
                continue;
            }
            $phone = Values::str($r['phone_number'] ?? '', 50);
            $rows[] = [$orgRef, $campaignRef, $id, $phone, Values::phoneKey($phone), Values::str($r['recipient_name'] ?? '', 255),
                Values::str($r['status'] ?? '', 20), Values::uuid($r['message_id'] ?? null), Values::str($r['error_message'] ?? '', 500) ?: null,
                Values::utc($r['sent_at'] ?? null), Values::utc($r['delivered_at'] ?? null), Values::utc($r['read_at'] ?? null), $now];
        }
        foreach (array_chunk($rows, self::BATCH) as $chunk) {
            $this->db->run(
                'INSERT INTO wr_recipients (org_ref, campaign_ref, recipient_id, phone, phone_key, name, status, message_id, error_message, sent_at, delivered_at, read_at, synced_at)
                 VALUES ' . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')) . '
                 ON DUPLICATE KEY UPDATE campaign_ref = VALUES(campaign_ref), phone = VALUES(phone), phone_key = COALESCE(VALUES(phone_key), phone_key),
                     name = VALUES(name), status = VALUES(status), message_id = COALESCE(VALUES(message_id), message_id),
                     error_message = VALUES(error_message), sent_at = COALESCE(VALUES(sent_at), sent_at),
                     delivered_at = COALESCE(VALUES(delivered_at), delivered_at), read_at = COALESCE(VALUES(read_at), read_at), synced_at = VALUES(synced_at)',
                array_merge(...$chunk)
            );
        }
        return count($rows);
    }

    /**
     * @param array<mixed> $c one item of GET /api/contacts
     */
    public function upsertContact(int $orgRef, array $c, string $now): ?string
    {
        $id = Values::uuid($c['id'] ?? null);
        if ($id === null) {
            return null;
        }
        $phone = Values::str($c['phone_number'] ?? '', 50);
        $name = Values::str($c['profile_name'] ?? ($c['name'] ?? ''), 255);
        $this->db->run(
            'INSERT INTO wr_contacts (org_ref, contact_id, phone, phone_key, name, whatsapp_account, last_message_at, last_inbound_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE phone = IF(VALUES(phone) = \'\', phone, VALUES(phone)), phone_key = COALESCE(VALUES(phone_key), phone_key),
                 name = IF(VALUES(name) = \'\', name, VALUES(name)), whatsapp_account = IF(VALUES(whatsapp_account) = \'\', whatsapp_account, VALUES(whatsapp_account)),
                 last_message_at = GREATEST(COALESCE(last_message_at, VALUES(last_message_at)), COALESCE(VALUES(last_message_at), last_message_at)),
                 last_inbound_at = GREATEST(COALESCE(last_inbound_at, VALUES(last_inbound_at)), COALESCE(VALUES(last_inbound_at), last_inbound_at)),
                 updated_at = VALUES(updated_at)',
            [$orgRef, $id, $phone, Values::phoneKey($phone), $name, Values::str($c['whatsapp_account'] ?? '', 100),
                Values::utc($c['last_message_at'] ?? null), Values::utc($c['last_inbound_at'] ?? null), $now, $now]
        );
        return $id;
    }

    /**
     * Messages from the history API (source "api") or a webhook (source "webhook"). The API is the
     * authority for time and delivery status; a webhook row is completed when the API sees it later.
     *
     * @param list<array<mixed>> $messages
     * @return array{stored: int, oldest_id: ?string, oldest_at: ?string, newest_at: ?string}
     */
    public function upsertMessages(int $orgRef, string $contactId, array $messages, string $source, bool $storeText, string $now): array
    {
        $rows = [];
        $oldest = null;
        $oldestAt = null;
        $newestAt = null;
        foreach ($messages as $m) {
            $id = Values::uuid($m['id'] ?? ($m['message_id'] ?? null));
            $direction = Values::direction($m['direction'] ?? null);
            $at = Values::utc($m['created_at'] ?? null);
            if ($id === null || $direction === null || $at === null) {
                continue;
            }
            if ($oldestAt === null || $at < $oldestAt) {
                $oldestAt = $at;
                $oldest = $id;
            }
            $newestAt = $newestAt === null || $at > $newestAt ? $at : $newestAt;
            $text = Values::text($m['content'] ?? '');
            $rows[] = [$orgRef, $id, Values::uuid($m['contact_id'] ?? null) ?? $contactId, Values::str($m['whatsapp_account'] ?? '', 100), $direction,
                substr((string) preg_replace('/[^a-z_]/', '', strtolower(Values::str($m['message_type'] ?? '', 40))), 0, 32),
                $storeText && $text !== '' ? $text : null, Values::str($m['status'] ?? '', 20), Values::uuid($m['reply_to_message_id'] ?? null), $at, $source, $now];
        }
        foreach (array_chunk($rows, self::BATCH) as $chunk) {
            $this->db->run(
                'INSERT INTO wr_messages (org_ref, message_id, contact_id, whatsapp_account, direction, message_type, content, status, reply_to_message_id, created_at, source, synced_at)
                 VALUES ' . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')) . '
                 ON DUPLICATE KEY UPDATE
                     status = IF(VALUES(source) = \'api\' AND VALUES(status) <> \'\', VALUES(status), status),
                     created_at = IF(VALUES(source) = \'api\', VALUES(created_at), created_at),
                     content = COALESCE(content, VALUES(content)),
                     reply_to_message_id = COALESCE(reply_to_message_id, VALUES(reply_to_message_id)),
                     message_type = IF(message_type = \'\', VALUES(message_type), message_type),
                     whatsapp_account = IF(whatsapp_account = \'\', VALUES(whatsapp_account), whatsapp_account),
                     source = IF(VALUES(source) = \'api\', \'api\', source),
                     synced_at = VALUES(synced_at)',
                array_merge(...$chunk)
            );
        }
        return ['stored' => count($rows), 'oldest_id' => $oldest, 'oldest_at' => $oldestAt, 'newest_at' => $newestAt];
    }

    /** Erase stored message text older than the retention period (0 = keep). */
    public function pruneText(int $orgRef, int $retentionDays, string $now): int
    {
        if ($retentionDays <= 0) {
            return 0;
        }
        $cut = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') - $retentionDays * 86400);
        return $this->db->run('UPDATE wr_messages SET content = NULL WHERE org_ref = ? AND content IS NOT NULL AND created_at < ?', [$orgRef, $cut])->rowCount();
    }
}
