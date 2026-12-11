<?php

declare(strict_types=1);

namespace App\WatomateReport;

use App\Support\Database;

/**
 * Read side of the Watomate Report. Everything is aggregated by MySQL (indexes on organization,
 * campaign, contact and time); lists are paged on the server; nothing loads all messages into PHP.
 *
 * Definitions (also shown on the pages):
 *  - Sent / delivered / read / failed per campaign: Whatomate's own campaign counters.
 *  - Successful send: a recipient whose message reached "sent", "delivered" or "read".
 *  - Campaign reply: a reply attributed to the send (see Attribution), from the quote/button reply or
 *    the first customer message after the send; replies of customers who were already chatting are
 *    shown separately and not counted.
 *  - Response rate = sends with a campaign reply ÷ successful sends.
 *  - Engagement rate = sends that were read or replied to ÷ successful sends.
 *  - Delivery rate = delivered ÷ sent; read rate = read ÷ delivered (Whatomate counters).
 */
final class ReportQuery
{
    public const SENT_OK = "r.status IN ('sent','delivered','read')";
    public const DELIVERED = "(r.status IN ('delivered','read') OR r.delivered_at IS NOT NULL)";
    public const READ = "(r.status = 'read' OR r.read_at IS NOT NULL)";
    public const COUNTED = "(r.reply_count > 0 AND r.reply_source IN ('reply_to','after_send'))";
    /** One customer: the Whatomate contact, else the phone number. */
    public const CUSTOMER = "COALESCE(r.contact_id, r.phone_key, NULLIF(r.phone, ''), CAST(r.id AS CHAR))";

    public const RESPONSE_BUCKETS = ['Under 5 min', '5–30 min', '30–60 min', '1–6 hours', '6–24 hours', '1–3 days', 'Over 3 days'];

    public const CAMPAIGN_SORTS = [
        'date' => 'c.campaign_date DESC, c.id DESC',
        'name' => 'c.name ASC, c.id DESC',
        'recipients' => 'c.total_recipients DESC, c.id DESC',
        'replies' => 'replies DESC, c.campaign_date DESC',
        'response' => 'response_rate DESC, c.campaign_date DESC',
        'read' => 'read_rate DESC, c.campaign_date DESC',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array{id: int, name: string}> */
    public function organizations(): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
            $this->db->all('SELECT id, name FROM notify_organizations ORDER BY name'));
    }

    /** @return list<array{id: int, name: string, org_ref: int}> campaigns for filter lists (newest first) */
    public function campaignOptions(?int $org): array
    {
        $rows = $org === null
            ? $this->db->all("SELECT id, name, org_ref, campaign_date FROM wr_campaigns WHERE status <> 'draft' ORDER BY campaign_date DESC LIMIT 500")
            : $this->db->all("SELECT id, name, org_ref, campaign_date FROM wr_campaigns WHERE status <> 'draft' AND org_ref = ? ORDER BY campaign_date DESC LIMIT 500", [$org]);
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'org_ref' => (int) $r['org_ref'], 'date' => (string) $r['campaign_date']], $rows);
    }

    /** @return list<string> */
    public function templateOptions(?int $org): array
    {
        $sql = "SELECT DISTINCT template_name FROM wr_campaigns WHERE template_name <> ''" . ($org !== null ? ' AND org_ref = ?' : '') . ' ORDER BY template_name LIMIT 500';
        return array_column($this->db->all($sql, $org !== null ? [$org] : []), 'template_name');
    }

    /** @return list<string> */
    public function accountOptions(?int $org): array
    {
        $sql = "SELECT DISTINCT whatsapp_account FROM wr_campaigns WHERE whatsapp_account <> ''" . ($org !== null ? ' AND org_ref = ?' : '') . ' ORDER BY whatsapp_account LIMIT 100';
        return array_column($this->db->all($sql, $org !== null ? [$org] : []), 'whatsapp_account');
    }

    // ---------------------------------------------------------------- campaigns

    /**
     * Campaign totals for a range (Whatomate counters + attributed replies).
     *
     * @return array<string, int|float|null>
     */
    public function campaignSummary(string $start, string $end, ReportFilter $f): array
    {
        [$where, $params] = $this->campaignWhere($f, $start, $end);
        $c = $this->db->one(
            "SELECT COUNT(*) AS campaigns, COALESCE(SUM(c.total_recipients), 0) AS recipients, COALESCE(SUM(c.sent_count), 0) AS sent,
                    COALESCE(SUM(c.delivered_count), 0) AS delivered, COALESCE(SUM(c.read_count), 0) AS read_n, COALESCE(SUM(c.failed_count), 0) AS failed,
                    COALESCE(SUM(c.recipients_synced_at IS NULL), 0) AS pending
             FROM wr_campaigns c WHERE {$where}",
            $params
        ) ?? [];
        $r = $this->db->one(
            'SELECT ' . self::replyColumns() . " FROM wr_recipients r JOIN wr_campaigns c ON c.id = r.campaign_ref WHERE {$where}",
            $params
        ) ?? [];
        $out = array_map(static fn ($v) => $v === null ? null : (is_numeric($v) && !str_contains((string) $v, '.') ? (int) $v : (float) $v), $c + $r);
        return self::rates($out) + $out;
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function campaignRows(string $start, string $end, ReportFilter $f, string $sort, int $limit, int $offset): array
    {
        [$where, $params] = $this->campaignWhere($f, $start, $end);
        [$where2, $params2] = $this->campaignWhere($f, $start, $end, 'c2');
        $order = self::CAMPAIGN_SORTS[$sort] ?? self::CAMPAIGN_SORTS['date'];
        $total = (int) $this->db->value("SELECT COUNT(*) FROM wr_campaigns c WHERE {$where}", $params);
        $rows = $this->db->all(
            "SELECT c.*, o.name AS org_name, s.*,
                    CASE WHEN c.sent_count > 0 THEN c.delivered_count / c.sent_count END AS delivery_rate,
                    CASE WHEN c.delivered_count > 0 THEN c.read_count / c.delivered_count END AS read_rate,
                    CASE WHEN s.sent_ok > 0 THEN s.replied_sends / s.sent_ok END AS response_rate
             FROM wr_campaigns c
             JOIN notify_organizations o ON o.id = c.org_ref
             LEFT JOIN (
                 SELECT r.campaign_ref, " . self::replyColumns() . "
                 FROM wr_recipients r JOIN wr_campaigns c2 ON c2.id = r.campaign_ref
                 WHERE {$where2}
                 GROUP BY r.campaign_ref
             ) s ON s.campaign_ref = c.id
             WHERE {$where}
             ORDER BY {$order}
             LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            array_merge($params2, $params)
        );
        return ['rows' => array_map(static fn (array $row): array => self::rates($row) + $row, $rows), 'total' => $total];
    }

    /** @return array<string, mixed>|null one campaign with its totals */
    public function campaign(int $id): ?array
    {
        $c = $this->db->one('SELECT c.*, o.name AS org_name FROM wr_campaigns c JOIN notify_organizations o ON o.id = c.org_ref WHERE c.id = ?', [$id]);
        if ($c === null) {
            return null;
        }
        $r = $this->db->one('SELECT ' . self::replyColumns() . ' FROM wr_recipients r WHERE r.campaign_ref = ?', [$id]) ?? [];
        $row = $c + $r;
        $row['read_n'] = $c['read_count'];
        $row['sent'] = $c['sent_count'];
        $row['delivered'] = $c['delivered_count'];
        return self::rates($row) + $row;
    }

    // ---------------------------------------------------------------- engagement (per send)

    /**
     * Campaign sends with their reply information.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function engagementRows(string $start, string $end, ReportFilter $f, int $limit, int $offset, bool $withPeriod = true): array
    {
        [$where, $params] = $this->campaignWhere($f, $withPeriod ? $start : null, $withPeriod ? $end : null);
        [$extra, $extraParams] = $this->engagementWhere($f);
        $from = "FROM wr_recipients r
                 JOIN wr_campaigns c ON c.id = r.campaign_ref
                 JOIN notify_organizations o ON o.id = c.org_ref
                 LEFT JOIN wr_contacts ct ON ct.org_ref = r.org_ref AND ct.contact_id = r.contact_id
                 WHERE {$where}{$extra}";
        $all = array_merge($params, $extraParams);
        $total = (int) $this->db->value("SELECT COUNT(*) {$from}", $all);
        $rows = $this->db->all(
            "SELECT r.*, c.name AS campaign_name, c.campaign_id AS wa_campaign_id, c.template_name, c.campaign_date, o.name AS org_name,
                    COALESCE(NULLIF(ct.name, ''), r.name) AS customer_name, COALESCE(NULLIF(ct.phone, ''), r.phone) AS customer_phone, ct.id AS contact_ref,
                    (SELECT m.content FROM wr_messages m WHERE m.org_ref = r.org_ref AND m.contact_id = r.contact_id AND m.direction = 'incoming'
                       AND m.created_at = r.first_reply_at ORDER BY m.id LIMIT 1) AS first_reply_text
             {$from}
             ORDER BY COALESCE(r.first_reply_at, r.sent_at, c.campaign_date) DESC, r.id DESC
             LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $all
        );
        return ['rows' => array_map(static fn (array $row): array => $row + ['engagement' => self::engagementOf($row)], $rows), 'total' => $total];
    }

    /** @param array<string, mixed> $r recipient row */
    public static function engagementOf(array $r): string
    {
        $counted = (int) $r['reply_count'] > 0 && in_array($r['reply_source'], Attribution::COUNTED_SOURCES, true);
        return match (true) {
            $r['status'] === 'failed' => 'Failed to send',
            $counted && (int) $r['ongoing'] === 1 => 'Ongoing conversation',
            $counted && (int) $r['reply_count'] >= 2 => 'Replied several times',
            $counted => 'Replied once',
            $r['reply_source'] === 'existing_conversation' => 'Already chatting',
            in_array($r['status'], ['sent', 'delivered', 'read'], true) => 'No reply',
            default => ucfirst((string) ($r['status'] ?: 'pending')),
        };
    }

    // ---------------------------------------------------------------- customer record

    /** @return array<string, mixed>|null */
    public function contact(int $orgRef, string $contactId): ?array
    {
        return $this->db->one(
            'SELECT ct.*, o.name AS org_name,
                    (SELECT COUNT(*) FROM wr_messages m WHERE m.org_ref = ct.org_ref AND m.contact_id = ct.contact_id) AS messages,
                    (SELECT COUNT(*) FROM wr_messages m WHERE m.org_ref = ct.org_ref AND m.contact_id = ct.contact_id AND m.direction = \'incoming\') AS inbound,
                    (SELECT MIN(m.created_at) FROM wr_messages m WHERE m.org_ref = ct.org_ref AND m.contact_id = ct.contact_id) AS first_message_at
             FROM wr_contacts ct JOIN notify_organizations o ON o.id = ct.org_ref
             WHERE ct.org_ref = ? AND ct.contact_id = ?',
            [$orgRef, $contactId]
        );
    }

    /** @return list<array<string, mixed>> campaign sends to this customer, newest first */
    public function contactSends(int $orgRef, string $contactId): array
    {
        $rows = $this->db->all(
            'SELECT r.*, c.name AS campaign_name, c.template_name, c.id AS campaign_ref FROM wr_recipients r JOIN wr_campaigns c ON c.id = r.campaign_ref
             WHERE r.org_ref = ? AND r.contact_id = ? ORDER BY COALESCE(r.sent_at, c.campaign_date) DESC LIMIT 200',
            [$orgRef, $contactId]
        );
        return array_map(static fn (array $row): array => $row + ['engagement' => self::engagementOf($row)], $rows);
    }

    /**
     * Stored conversation, newest first, with campaign messages marked.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function contactMessages(int $orgRef, string $contactId, int $limit, int $offset): array
    {
        $total = (int) $this->db->value('SELECT COUNT(*) FROM wr_messages WHERE org_ref = ? AND contact_id = ?', [$orgRef, $contactId]);
        $rows = $this->db->all(
            'SELECT m.*, c.name AS campaign_name, c.id AS campaign_ref
             FROM wr_messages m
             LEFT JOIN wr_recipients r ON r.org_ref = m.org_ref AND r.message_id = m.message_id
             LEFT JOIN wr_campaigns c ON c.id = r.campaign_ref
             WHERE m.org_ref = ? AND m.contact_id = ?
             ORDER BY m.created_at DESC, m.id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            [$orgRef, $contactId]
        );
        return ['rows' => $rows, 'total' => $total];
    }

    // ---------------------------------------------------------------- trends and charts

    /** @return array<string, array{out: int, in: int}> local date => counts */
    public function dailyInOut(Period $p, ReportFilter $f): array
    {
        [$where, $params] = $this->messageWhere($f, $p->start, $p->end);
        $day = $this->localDate('m.created_at', $p);
        $series = array_fill_keys($p->dates(), ['out' => 0, 'in' => 0]);
        foreach ($this->db->all("SELECT {$day} AS d, m.direction, COUNT(*) AS n FROM wr_messages m WHERE {$where} GROUP BY d, m.direction", $params) as $row) {
            if (isset($series[$row['d']])) {
                $series[$row['d']][$row['direction'] === 'incoming' ? 'in' : 'out'] += (int) $row['n'];
            }
        }
        return $series;
    }

    /** @return array<string, array{sent: int, delivered: int, read: int, replied: int}> local date => campaign activity */
    public function dailyCampaignActivity(Period $p, ReportFilter $f): array
    {
        [$where, $params] = $this->campaignWhere($f, null, null);
        $series = array_fill_keys($p->dates(), ['sent' => 0, 'delivered' => 0, 'read' => 0, 'replied' => 0]);
        $parts = [
            'sent' => ['r.sent_at', self::SENT_OK . " OR r.status = 'failed'"],
            'delivered' => ['r.delivered_at', '1 = 1'],
            'read' => ['r.read_at', '1 = 1'],
            'replied' => ['r.first_reply_at', self::COUNTED],
        ];
        foreach ($parts as $key => [$col, $cond]) {
            $day = $this->localDate($col, $p);
            $rows = $this->db->all(
                "SELECT {$day} AS d, COUNT(*) AS n FROM wr_recipients r JOIN wr_campaigns c ON c.id = r.campaign_ref
                 WHERE {$where} AND {$col} >= ? AND {$col} < ? AND ({$cond}) GROUP BY d",
                array_merge($params, [$p->start, $p->end])
            );
            foreach ($rows as $row) {
                if (isset($series[$row['d']])) {
                    $series[$row['d']][$key] = (int) $row['n'];
                }
            }
        }
        return $series;
    }

    /**
     * Time from a campaign send to the customer's first reply (campaign replies only).
     *
     * @return array{buckets: list<int>, average: ?float, count: int}
     */
    public function campaignResponseTimes(string $start, string $end, ReportFilter $f, ?int $campaignRef = null): array
    {
        if ($campaignRef !== null) {
            $where = 'r.campaign_ref = ?';
            $params = [$campaignRef];
        } else {
            [$where, $params] = $this->campaignWhere($f, $start, $end);
        }
        $rows = $this->db->all(
            'SELECT ' . self::bucketSql('r.response_seconds') . " AS b, COUNT(*) AS n, SUM(r.response_seconds) AS total
             FROM wr_recipients r JOIN wr_campaigns c ON c.id = r.campaign_ref
             WHERE {$where} AND " . self::COUNTED . ' AND r.response_seconds IS NOT NULL GROUP BY b',
            $params
        );
        return self::bucketResult($rows);
    }

    /**
     * Customer response time over all messages: business message → next customer message (≤ 7 days).
     *
     * @return array{buckets: list<int>, average: ?float, count: int}
     */
    public function messageResponseTimes(string $start, string $end, ReportFilter $f): array
    {
        [$where, $params] = $this->messageWhere($f, gmdate('Y-m-d H:i:s', strtotime($start . ' UTC') - 7 * 86400), $end);
        $rows = $this->db->all(
            'SELECT ' . self::bucketSql('y.s') . " AS b, COUNT(*) AS n, SUM(y.s) AS total FROM (
                 SELECT TIMESTAMPDIFF(SECOND, x.prev_at, x.created_at) AS s FROM (
                     SELECT m.direction, m.created_at,
                            LAG(m.direction) OVER (PARTITION BY m.org_ref, m.contact_id ORDER BY m.created_at, m.id) AS prev_dir,
                            LAG(m.created_at) OVER (PARTITION BY m.org_ref, m.contact_id ORDER BY m.created_at, m.id) AS prev_at
                     FROM wr_messages m WHERE {$where}
                 ) x WHERE x.direction = 'incoming' AND x.prev_dir = 'outgoing' AND x.created_at >= ?
             ) y WHERE y.s <= 604800 GROUP BY b",
            array_merge($params, [$start])
        );
        return self::bucketResult($rows);
    }

    /** @return list<array<string, mixed>> templates by campaign performance */
    public function templatePerformance(string $start, string $end, ReportFilter $f, int $limit = 20): array
    {
        [$where, $params] = $this->campaignWhere($f, $start, $end);
        [$where2, $params2] = $this->campaignWhere($f, $start, $end, 'c2');
        $rows = $this->db->all(
            "SELECT t.template_name, t.campaigns, t.sent, t.delivered, t.read_n, t.failed, s.sent_ok, s.replied_sends, s.repliers, s.replies, s.engaged, s.avg_response
             FROM (
                 SELECT c.template_name, COUNT(*) AS campaigns, SUM(c.sent_count) AS sent, SUM(c.delivered_count) AS delivered, SUM(c.read_count) AS read_n, SUM(c.failed_count) AS failed
                 FROM wr_campaigns c WHERE {$where} GROUP BY c.template_name
             ) t LEFT JOIN (
                 SELECT c2.template_name, " . self::replyColumns() . "
                 FROM wr_recipients r JOIN wr_campaigns c2 ON c2.id = r.campaign_ref WHERE {$where2} GROUP BY c2.template_name
             ) s ON s.template_name = t.template_name
             ORDER BY CASE WHEN s.sent_ok > 0 THEN s.replied_sends / s.sent_ok ELSE -1 END DESC, t.sent DESC
             LIMIT " . max(1, $limit),
            array_merge($params, $params2)
        );
        return array_map(static fn (array $row): array => self::rates($row) + $row, $rows);
    }

    // ---------------------------------------------------------------- organization-wide engagement

    /** @return array<string, int|float|null> */
    public function messageSummary(string $start, string $end, ReportFilter $f): array
    {
        [$where, $params] = $this->messageWhere($f, $start, $end);
        $row = $this->db->one(
            "SELECT COALESCE(SUM(m.direction = 'outgoing'), 0) AS outbound, COALESCE(SUM(m.direction = 'incoming'), 0) AS inbound,
                    COUNT(DISTINCT CASE WHEN m.direction = 'outgoing' THEN CONCAT(m.org_ref, ':', m.contact_id) END) AS contacted,
                    COUNT(DISTINCT CASE WHEN m.direction = 'incoming' THEN CONCAT(m.org_ref, ':', m.contact_id) END) AS repliers,
                    COALESCE(SUM(m.direction = 'outgoing' AND m.status = 'failed'), 0) AS out_failed,
                    COALESCE(SUM(m.direction = 'outgoing' AND m.status IN ('delivered', 'read')), 0) AS out_delivered,
                    COALESCE(SUM(m.direction = 'outgoing' AND m.status = 'read'), 0) AS out_read
             FROM wr_messages m WHERE {$where}",
            $params
        ) ?? [];
        return array_map('intval', $row);
    }

    /**
     * Organization-wide customer engagement for a range.
     *
     * @return array<string, int|float|null>
     */
    public function engagementSummary(Period $p, ReportFilter $f, int $now): array
    {
        $out = $this->messageSummary($p->start, $p->end, $f);
        [$where, $params] = $this->messageWhere($f, $p->start, $p->end);
        [$orgWhere, $orgParams] = $this->messageWhere($f, null, null, 'i');
        $out['never_replied'] = (int) $this->db->value(
            "SELECT COUNT(DISTINCT m.org_ref, m.contact_id) FROM wr_messages m
             WHERE {$where} AND m.direction = 'outgoing'
               AND NOT EXISTS (SELECT 1 FROM wr_messages i WHERE i.org_ref = m.org_ref AND i.contact_id = m.contact_id AND i.direction = 'incoming')",
            $params
        );
        $out['no_reply_in_period'] = (int) $this->db->value(
            "SELECT COUNT(DISTINCT m.org_ref, m.contact_id) FROM wr_messages m
             WHERE {$where} AND m.direction = 'outgoing'
               AND NOT EXISTS (SELECT 1 FROM wr_messages i WHERE i.org_ref = m.org_ref AND i.contact_id = m.contact_id AND i.direction = 'incoming' AND i.created_at >= ?)",
            array_merge($params, [$p->start])
        );
        $out['first_time'] = (int) $this->db->value(
            "SELECT COUNT(*) FROM (
                 SELECT i.org_ref, i.contact_id, MIN(i.created_at) AS first_in FROM wr_messages i
                 WHERE {$orgWhere} AND i.direction = 'incoming' GROUP BY i.org_ref, i.contact_id
             ) x WHERE x.first_in >= ? AND x.first_in < ?",
            array_merge($orgParams, [$p->start, $p->end])
        );
        $out['returning'] = max(0, $out['repliers'] - $out['first_time']);
        $day = $this->localDate('m.created_at', $p);
        $out['repeat'] = (int) $this->db->value(
            "SELECT COUNT(*) FROM (SELECT m.org_ref, m.contact_id FROM wr_messages m WHERE {$where} AND m.direction = 'incoming'
             GROUP BY m.org_ref, m.contact_id HAVING COUNT(DISTINCT {$day}) >= 2) x",
            $params
        );
        [$nowWhere, $nowParams] = $this->messageWhere($f, gmdate('Y-m-d H:i:s', $now - 86400), gmdate('Y-m-d H:i:s', $now + 60));
        $out['open_now'] = (int) $this->db->value("SELECT COUNT(DISTINCT m.org_ref, m.contact_id) FROM wr_messages m WHERE {$nowWhere} AND m.direction = 'incoming'", $nowParams);
        $out['avg_replies'] = $out['repliers'] > 0 ? round($out['inbound'] / $out['repliers'], 2) : null;
        $times = $this->messageResponseTimes($p->start, $p->end, $f);
        $out['avg_response'] = $times['average'];
        $out['response_samples'] = $times['count'];
        return $out;
    }

    /**
     * Inbound/outbound messages and unique customers who wrote, per day, week or month.
     *
     * @return array<string, array{in: int, out: int, repliers: int, new: int}>
     */
    public function engagementTrend(Period $p, ReportFilter $f): array
    {
        [$where, $params] = $this->messageWhere($f, $p->start, $p->end);
        [$orgWhere, $orgParams] = $this->messageWhere($f, null, null, 'i');
        $bucket = $this->bucketExpr('m.created_at', $p, $f->granularity);
        $firstBucket = $this->bucketExpr('fi.first_in', $p, $f->granularity);
        $series = [];
        foreach ($this->bucketLabels($p, $f->granularity) as $label) {
            $series[$label] = ['in' => 0, 'out' => 0, 'repliers' => 0, 'new' => 0];
        }
        foreach ($this->db->all(
            "SELECT {$bucket} AS b, COALESCE(SUM(m.direction = 'incoming'), 0) AS in_n, COALESCE(SUM(m.direction = 'outgoing'), 0) AS out_n,
                    COUNT(DISTINCT CASE WHEN m.direction = 'incoming' THEN CONCAT(m.org_ref, ':', m.contact_id) END) AS repliers
             FROM wr_messages m WHERE {$where} GROUP BY b",
            $params
        ) as $row) {
            if (isset($series[$row['b']])) {
                $series[$row['b']] = ['in' => (int) $row['in_n'], 'out' => (int) $row['out_n'], 'repliers' => (int) $row['repliers'], 'new' => 0];
            }
        }
        foreach ($this->db->all(
            "SELECT x.b, SUM(x.b = {$firstBucket}) AS new_n FROM (
                 SELECT DISTINCT {$bucket} AS b, m.org_ref, m.contact_id FROM wr_messages m WHERE {$where} AND m.direction = 'incoming'
             ) x JOIN (
                 SELECT i.org_ref, i.contact_id, MIN(i.created_at) AS first_in FROM wr_messages i WHERE {$orgWhere} AND i.direction = 'incoming' GROUP BY i.org_ref, i.contact_id
             ) fi ON fi.org_ref = x.org_ref AND fi.contact_id = x.contact_id
             GROUP BY x.b",
            array_merge($params, $orgParams)
        ) as $row) {
            if (isset($series[$row['b']])) {
                $series[$row['b']]['new'] = (int) $row['new_n'];
            }
        }
        return $series;
    }

    /** @return list<array<string, mixed>> customers who wrote most in the range */
    public function mostEngaged(string $start, string $end, ReportFilter $f, int $limit = 10): array
    {
        [$where, $params] = $this->messageWhere($f, $start, $end);
        return $this->db->all(
            "SELECT m.org_ref, m.contact_id, COUNT(*) AS inbound, MIN(m.created_at) AS first_at, MAX(m.created_at) AS last_at,
                    COUNT(DISTINCT DATE(m.created_at)) AS active_days, MAX(ct.id) AS contact_ref, MAX(ct.name) AS name, MAX(ct.phone) AS phone, MAX(o.name) AS org_name
             FROM wr_messages m
             LEFT JOIN wr_contacts ct ON ct.org_ref = m.org_ref AND ct.contact_id = m.contact_id
             JOIN notify_organizations o ON o.id = m.org_ref
             WHERE {$where} AND m.direction = 'incoming'
             GROUP BY m.org_ref, m.contact_id ORDER BY inbound DESC, last_at DESC LIMIT " . max(1, $limit),
            $params
        );
    }

    /** @return list<array<string, mixed>> customers who wrote in the previous range but not in this one */
    public function declining(Period $p, ReportFilter $f, int $limit = 20): array
    {
        [$where, $params] = $this->messageWhere($f, $p->prevStart, $p->prevEnd);
        return $this->db->all(
            "SELECT m.org_ref, m.contact_id, COUNT(*) AS prev_inbound, MAX(m.created_at) AS last_at, MAX(ct.id) AS contact_ref, MAX(ct.name) AS name, MAX(ct.phone) AS phone, MAX(o.name) AS org_name
             FROM wr_messages m
             LEFT JOIN wr_contacts ct ON ct.org_ref = m.org_ref AND ct.contact_id = m.contact_id
             JOIN notify_organizations o ON o.id = m.org_ref
             WHERE {$where} AND m.direction = 'incoming'
               AND NOT EXISTS (SELECT 1 FROM wr_messages n WHERE n.org_ref = m.org_ref AND n.contact_id = m.contact_id AND n.direction = 'incoming' AND n.created_at >= ? AND n.created_at < ?)
             GROUP BY m.org_ref, m.contact_id ORDER BY prev_inbound DESC, last_at DESC LIMIT " . max(1, $limit),
            array_merge($params, [$p->start, $p->end])
        );
    }

    /** @return list<array<string, mixed>> per organization */
    public function organizationBreakdown(string $start, string $end, ReportFilter $f): array
    {
        $rows = [];
        foreach ($this->organizations() as $o) {
            if ($f->org !== null && $f->org !== $o['id']) {
                continue;
            }
            $of = new ReportFilter(org: $o['id'], account: $f->account);
            $rows[] = ['org_ref' => $o['id'], 'org_name' => $o['name']] + $this->messageSummary($start, $end, $of) + array_map(
                static fn ($v) => $v,
                array_intersect_key($this->campaignSummary($start, $end, $of), array_flip(['campaigns', 'sent', 'sent_ok', 'replied_sends', 'repliers', 'response_rate']))
            );
        }
        return $rows;
    }

    /** What the stored data covers, so empty results are not mistaken for zero activity. @return array<string, mixed> */
    public function coverage(?int $org): array
    {
        $w = $org === null ? '1 = 1' : 'org_ref = ' . (int) $org;
        return $this->db->one(
            "SELECT (SELECT MIN(created_at) FROM wr_messages WHERE {$w}) AS first_message_at,
                    (SELECT COUNT(*) FROM wr_messages WHERE {$w}) AS messages,
                    (SELECT COUNT(*) FROM wr_contacts WHERE {$w}) AS contacts,
                    (SELECT COUNT(*) FROM wr_campaigns WHERE {$w}) AS campaigns,
                    (SELECT COUNT(*) FROM wr_campaigns WHERE {$w} AND recipients_synced_at IS NULL AND status <> 'draft' AND sent_count + failed_count > 0) AS campaigns_pending,
                    (SELECT COUNT(*) FROM wr_recipients WHERE {$w} AND contact_id IS NULL AND status IN ('sent','delivered','read')) AS unlinked,
                    (SELECT COUNT(*) FROM wr_recipients WHERE {$w} AND phone_key IS NULL AND phone <> '') AS masked,
                    (SELECT MAX(last_ok_at) FROM wr_org_state WHERE {$w}) AS last_sync_at"
        ) ?? [];
    }

    // ---------------------------------------------------------------- helpers

    private static function replyColumns(): string
    {
        $ok = self::SENT_OK;
        $counted = self::COUNTED;
        $read = self::READ;
        $customer = self::CUSTOMER;
        return "COALESCE(SUM(CASE WHEN {$counted} THEN r.reply_count ELSE 0 END), 0) AS replies,
                COUNT(DISTINCT CASE WHEN {$counted} THEN {$customer} END) AS repliers,
                COALESCE(SUM(CASE WHEN {$counted} THEN 1 ELSE 0 END), 0) AS replied_sends,
                COALESCE(SUM(CASE WHEN {$ok} THEN 1 ELSE 0 END), 0) AS sent_ok,
                COUNT(DISTINCT CASE WHEN {$ok} THEN {$customer} END) AS contacted,
                COALESCE(SUM(CASE WHEN {$ok} AND r.reply_count = 0 THEN 1 ELSE 0 END), 0) AS no_reply,
                COALESCE(SUM(CASE WHEN {$ok} AND ({$read} OR {$counted}) THEN 1 ELSE 0 END), 0) AS engaged,
                COALESCE(SUM(CASE WHEN r.reply_source = 'existing_conversation' THEN 1 ELSE 0 END), 0) AS existing,
                COALESCE(SUM(CASE WHEN {$counted} AND r.ongoing = 1 THEN 1 ELSE 0 END), 0) AS ongoing,
                COALESCE(SUM(CASE WHEN {$counted} AND r.reply_count >= 2 THEN 1 ELSE 0 END), 0) AS multiple,
                COALESCE(SUM(CASE WHEN {$counted} AND r.reply_source = 'reply_to' THEN 1 ELSE 0 END), 0) AS quoted,
                AVG(CASE WHEN {$counted} THEN r.response_seconds END) AS avg_response,
                COALESCE(SUM(CASE WHEN {$ok} AND r.contact_id IS NULL THEN 1 ELSE 0 END), 0) AS unlinked";
    }

    /**
     * Rates from summed counters; null (shown as "—") when the denominator is zero.
     *
     * @param array<string, mixed> $r
     * @return array<string, ?float>
     */
    public static function rates(array $r): array
    {
        $div = static fn ($a, $b): ?float => is_numeric($b) && (float) $b > 0 && is_numeric($a) ? (float) $a / (float) $b : null;
        $sent = $r['sent'] ?? $r['sent_count'] ?? null;
        $delivered = $r['delivered'] ?? $r['delivered_count'] ?? null;
        $read = $r['read_n'] ?? $r['read_count'] ?? null;
        return [
            'delivery_rate' => $div($delivered, $sent),
            'read_rate' => $div($read, $delivered),
            'response_rate' => $div($r['replied_sends'] ?? null, $r['sent_ok'] ?? null),
            'engagement_rate' => $div($r['engaged'] ?? null, $r['sent_ok'] ?? null),
            'non_responders' => isset($r['contacted'], $r['repliers']) && $r['contacted'] !== null ? max(0, (int) $r['contacted'] - (int) $r['repliers']) : null,
        ];
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function campaignWhere(ReportFilter $f, ?string $start, ?string $end, string $a = 'c'): array
    {
        $where = ["{$a}.status <> 'draft'"];
        $params = [];
        if ($start !== null) {
            $where[] = "{$a}.campaign_date >= ?";
            $params[] = $start;
        }
        if ($end !== null) {
            $where[] = "{$a}.campaign_date < ?";
            $params[] = $end;
        }
        foreach (['org' => 'org_ref', 'campaign' => 'id'] as $prop => $col) {
            if ($f->{$prop} !== null) {
                $where[] = "{$a}.{$col} = ?";
                $params[] = $f->{$prop};
            }
        }
        if ($f->account !== '') {
            $where[] = "{$a}.whatsapp_account = ?";
            $params[] = $f->account;
        }
        if ($f->template !== '') {
            $where[] = "{$a}.template_name = ?";
            $params[] = $f->template;
        }
        return [implode(' AND ', $where), $params];
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function engagementWhere(ReportFilter $f): array
    {
        $sql = '';
        $params = [];
        $sql .= match ($f->engagement) {
            'replied' => ' AND ' . self::COUNTED,
            'multiple' => ' AND ' . self::COUNTED . ' AND r.reply_count >= 2',
            'not_continued' => ' AND ' . self::COUNTED . ' AND r.ongoing = 0',
            'ongoing' => ' AND ' . self::COUNTED . ' AND r.ongoing = 1',
            'existing' => " AND r.reply_source = 'existing_conversation'",
            'no_reply' => ' AND ' . self::SENT_OK . ' AND r.reply_count = 0',
            'failed' => " AND r.status = 'failed'",
            default => '',
        };
        if ($f->q !== '') {
            $like = '%' . addcslashes($f->q, '%_\\') . '%';
            $sql .= ' AND (r.name LIKE ? OR r.phone LIKE ? OR ct.name LIKE ? OR ct.phone LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }
        return [$sql, $params];
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function messageWhere(ReportFilter $f, ?string $start, ?string $end, string $a = 'm'): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($f->org !== null) {
            $where[] = "{$a}.org_ref = ?";
            $params[] = $f->org;
        }
        if ($start !== null) {
            $where[] = "{$a}.created_at >= ?";
            $params[] = $start;
        }
        if ($end !== null) {
            $where[] = "{$a}.created_at < ?";
            $params[] = $end;
        }
        if ($f->account !== '') {
            $where[] = "{$a}.whatsapp_account = ?";
            $params[] = $f->account;
        }
        return [implode(' AND ', $where), $params];
    }

    /** Offset of the viewer's zone in seconds (taken in the middle of the range). */
    private function offset(Period $p): int
    {
        $mid = (int) ((strtotime($p->start . ' UTC') + strtotime($p->end . ' UTC')) / 2);
        return (new \DateTimeZone($p->zone))->getOffset(new \DateTimeImmutable('@' . $mid));
    }

    private function localDate(string $col, Period $p): string
    {
        return 'DATE(DATE_ADD(' . $col . ', INTERVAL ' . $this->offset($p) . ' SECOND))';
    }

    private function bucketExpr(string $col, Period $p, string $granularity): string
    {
        $d = $this->localDate($col, $p);
        return match ($granularity) {
            'week' => "DATE_FORMAT(DATE_SUB({$d}, INTERVAL WEEKDAY({$d}) DAY), '%Y-%m-%d')",
            'month' => "DATE_FORMAT({$d}, '%Y-%m-01')",
            default => "DATE_FORMAT({$d}, '%Y-%m-%d')",
        };
    }

    /** @return list<string> */
    private function bucketLabels(Period $p, string $granularity): array
    {
        $labels = [];
        foreach ($p->dates() as $d) {
            $dt = new \DateTimeImmutable($d);
            $labels[] = match ($granularity) {
                'week' => $dt->modify('-' . ((int) $dt->format('N') - 1) . ' days')->format('Y-m-d'),
                'month' => $dt->format('Y-m-01'),
                default => $d,
            };
        }
        return array_values(array_unique($labels));
    }

    private static function bucketSql(string $col): string
    {
        return "CASE WHEN {$col} < 300 THEN 0 WHEN {$col} < 1800 THEN 1 WHEN {$col} < 3600 THEN 2 WHEN {$col} < 21600 THEN 3
                     WHEN {$col} < 86400 THEN 4 WHEN {$col} < 259200 THEN 5 ELSE 6 END";
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{buckets: list<int>, average: ?float, count: int}
     */
    private static function bucketResult(array $rows): array
    {
        $buckets = array_fill(0, count(self::RESPONSE_BUCKETS), 0);
        $n = 0;
        $sum = 0.0;
        foreach ($rows as $row) {
            $buckets[(int) $row['b']] = (int) $row['n'];
            $n += (int) $row['n'];
            $sum += (float) $row['total'];
        }
        return ['buckets' => $buckets, 'average' => $n > 0 ? $sum / $n : null, 'count' => $n];
    }
}
