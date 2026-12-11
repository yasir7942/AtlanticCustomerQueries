<?php

declare(strict_types=1);

namespace App\WatomateReport;

use App\Support\Database;

/**
 * Links campaign sends to Whatomate contacts and attributes customer replies to them.
 *
 * Contact link (no guessing): the recipient's Whatomate message id appears in that contact's message
 * history, or the recipient's phone number equals the contact's phone number (digits only).
 *
 * Replies counted for a send: messages FROM the customer after the send, up to the attribution window
 * (default 72 h) and never past the next campaign sent to the same customer, so one reply is never
 * credited to two campaigns. Source of the reply:
 *   reply_to              the customer quoted / answered the campaign message itself (strongest)
 *   after_send            first customer message after the send, within the window
 *   existing_conversation the customer had already written in the N hours before the send, so the
 *                         reply probably belongs to that conversation: shown, NOT counted as a
 *                         campaign response (unless the customer quoted the campaign message)
 * Ongoing conversation: after the customer's first reply, the business answered and the customer
 * wrote again within the window.
 */
final class Attribution
{
    public const COUNTED_SOURCES = ['reply_to', 'after_send'];

    public function __construct(private readonly Database $db)
    {
    }

    public function linkContacts(int $orgRef): int
    {
        $n = $this->db->run(
            'UPDATE wr_recipients r JOIN wr_messages m ON m.org_ref = r.org_ref AND m.message_id = r.message_id
             SET r.contact_id = m.contact_id
             WHERE r.org_ref = ? AND r.contact_id IS NULL AND r.message_id IS NOT NULL',
            [$orgRef]
        )->rowCount();
        $n += $this->db->run(
            'UPDATE wr_recipients r JOIN wr_contacts c ON c.org_ref = r.org_ref AND c.phone_key = r.phone_key
             SET r.contact_id = c.contact_id
             WHERE r.org_ref = ? AND r.contact_id IS NULL AND r.phone_key IS NOT NULL',
            [$orgRef]
        )->rowCount();
        return $n;
    }

    /** Recalculate the sends of one campaign. */
    public function forCampaign(int $orgRef, int $campaignRef, int $attributionHours, int $conversationHours): void
    {
        $this->run($orgRef, 'a.campaign_ref = ?', [$campaignRef], $attributionHours, $conversationHours);
    }

    /** Recalculate the sends to some contacts (new messages arrived for them). @param list<string> $contactIds */
    public function forContacts(int $orgRef, array $contactIds, int $attributionHours, int $conversationHours): void
    {
        foreach (array_chunk(array_values(array_unique($contactIds)), 300) as $chunk) {
            $this->run($orgRef, 'a.contact_id IN (' . Database::placeholders(count($chunk)) . ')', $chunk, $attributionHours, $conversationHours);
        }
    }

    /** Recalculate sends made since $sinceUtc (still inside an attribution window). */
    public function sentSince(int $orgRef, string $sinceUtc, int $attributionHours, int $conversationHours): void
    {
        $this->run($orgRef, 'a.sent_at >= ?', [$sinceUtc], $attributionHours, $conversationHours);
    }

    /** Recalculate everything for the organization (after the window settings changed). */
    public function all(int $orgRef, int $attributionHours, int $conversationHours): void
    {
        foreach ($this->db->all('SELECT id FROM wr_campaigns WHERE org_ref = ?', [$orgRef]) as $c) {
            $this->forCampaign($orgRef, (int) $c['id'], $attributionHours, $conversationHours);
        }
    }

    /**
     * @param list<mixed> $scopeParams
     */
    private function run(int $orgRef, string $scope, array $scopeParams, int $hours, int $convHours): void
    {
        $base = array_merge([$orgRef], $scopeParams);
        $now = utc_now();
        $this->db->transaction(function () use ($scope, $base, $hours, $convHours, $now): void {
            // 1. Next campaign send to the same customer (the window never runs past it).
            $this->db->run(
                "UPDATE wr_recipients r JOIN (
                     SELECT a.id, MIN(b.sent_at) AS nxt
                     FROM wr_recipients a
                     LEFT JOIN wr_recipients b ON b.org_ref = a.org_ref AND b.contact_id = a.contact_id AND b.sent_at > a.sent_at
                     WHERE a.org_ref = ? AND {$scope} AND a.contact_id IS NOT NULL AND a.sent_at IS NOT NULL
                     GROUP BY a.id
                 ) t ON t.id = r.id
                 SET r.next_sent_at = t.nxt",
                $base
            );
            // 2. Reset, then count the customer's messages inside each window.
            $this->db->run(
                "UPDATE wr_recipients a SET a.reply_count = 0, a.first_reply_at = NULL, a.last_reply_at = NULL, a.response_seconds = NULL,
                     a.reply_source = NULL, a.ongoing = 0, a.attributed_at = ?
                 WHERE a.org_ref = ? AND {$scope}",
                array_merge([$now], $base)
            );
            $this->db->run(
                "UPDATE wr_recipients r JOIN (
                     SELECT a.id, COUNT(m.id) AS n, MIN(m.created_at) AS first_at, MAX(m.created_at) AS last_at,
                            MAX(CASE WHEN m.reply_to_message_id IS NOT NULL AND m.reply_to_message_id = a.message_id THEN 1 ELSE 0 END) AS quoted,
                            MAX(CASE WHEN p.id IS NULL THEN 0 ELSE 1 END) AS prior
                     FROM wr_recipients a
                     JOIN wr_messages m ON m.org_ref = a.org_ref AND m.contact_id = a.contact_id AND m.direction = 'incoming'
                          AND m.created_at > a.sent_at
                          AND m.created_at <= LEAST(a.sent_at + INTERVAL {$hours} HOUR, COALESCE(a.next_sent_at, '9999-12-31 00:00:00'))
                     LEFT JOIN wr_messages p ON p.id = (
                          SELECT p2.id FROM wr_messages p2
                          WHERE p2.org_ref = a.org_ref AND p2.contact_id = a.contact_id AND p2.direction = 'incoming'
                            AND p2.created_at < a.sent_at AND p2.created_at >= a.sent_at - INTERVAL {$convHours} HOUR
                          LIMIT 1)
                     WHERE a.org_ref = ? AND {$scope} AND a.contact_id IS NOT NULL AND a.sent_at IS NOT NULL
                     GROUP BY a.id
                 ) t ON t.id = r.id
                 SET r.reply_count = t.n, r.first_reply_at = t.first_at, r.last_reply_at = t.last_at,
                     r.response_seconds = TIMESTAMPDIFF(SECOND, r.sent_at, t.first_at),
                     r.reply_source = CASE WHEN t.quoted = 1 THEN 'reply_to' WHEN t.prior = 1 THEN 'existing_conversation' ELSE 'after_send' END",
                $base
            );
            // 3. Ongoing: the business answered after the first reply and the customer wrote again.
            $this->db->run(
                "UPDATE wr_recipients a SET a.ongoing = 1
                 WHERE a.org_ref = ? AND {$scope} AND a.reply_count >= 2 AND EXISTS (
                     SELECT 1 FROM wr_messages o
                     WHERE o.org_ref = a.org_ref AND o.contact_id = a.contact_id AND o.direction = 'outgoing'
                       AND o.created_at > a.first_reply_at AND o.created_at < a.last_reply_at)",
                $base
            );
        });
    }
}
