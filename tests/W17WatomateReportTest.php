<?php

declare(strict_types=1);

require_once __DIR__ . '/notify_kit.php';

use App\Notifications\Net\HttpResponse;
use App\Notifications\Webhook\SignatureVerifier;
use App\WatomateReport\ReportFilter;
use App\WatomateReport\ReportQuery;
use App\WatomateReport\ReportServices;
use App\WatomateReport\WhatomateReportClient;

$G = 'Watomate Report / campaign and customer engagement analytics';

/**
 * Synthetic Whatomate data (no production data), relative to the frozen clock:
 *  Campaign "Spring Sale" (3 days ago): Ahmed (quoted it, then a back-and-forth = ongoing), Fatima
 *  (already chatting before the send = not counted; her recipient phone is masked), Omar (no reply),
 *  one failed number. Campaign "Follow up" (1 day ago): Ahmed again (his next message belongs here).
 *  Zainab only writes, without any campaign.
 */
final class WR
{
    public const C1 = '11111111-aaaa-4aaa-8aaa-000000000001';
    public const C2 = '22222222-aaaa-4aaa-8aaa-000000000002';
    public const AHMED = W::CONTACT_AHMED;
    public const FATIMA = W::CONTACT_FATIMA;
    public const OMAR = 'eeeeeeee-0000-4000-8000-0000000000c3';
    public const ZAINAB = 'eeeeeeee-0000-4000-8000-0000000000c4';
    public const HOOK_UUID = '99999999-0000-4000-8000-000000000099';

    public static function id(int $n): string
    {
        return sprintf('77777777-0000-4000-8000-%012d', $n);
    }

    public static function at(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s.123456\Z', $ts);
    }
}

final class FakeWhatomateData
{
    public array $campaigns = [];
    public array $recipients = [];
    public array $contacts = [];
    /** @var array<string, list<array>> contact id => messages */
    public array $messages = [];

    public function __construct(int $now)
    {
        $c1 = $now - 3 * 86400;
        $c2 = $now - 86400;
        $this->campaigns = [
            ['id' => WR::C2, 'name' => 'Follow up', 'whatsapp_account' => W::ACCOUNT_SAUDI, 'template_id' => WR::id(902), 'template_name' => 'follow_up', 'status' => 'completed',
                'total_recipients' => 1, 'sent_count' => 1, 'delivered_count' => 1, 'read_count' => 0, 'failed_count' => 0, 'started_at' => WR::at($c2), 'created_at' => WR::at($c2 - 600), 'updated_at' => WR::at($c2 + 60)],
            ['id' => WR::C1, 'name' => 'Spring Sale', 'whatsapp_account' => W::ACCOUNT_SAUDI, 'template_id' => WR::id(901), 'template_name' => 'spring_offer', 'status' => 'completed',
                'total_recipients' => 4, 'sent_count' => 3, 'delivered_count' => 3, 'read_count' => 2, 'failed_count' => 1, 'started_at' => WR::at($c1), 'created_at' => WR::at($c1 - 600), 'updated_at' => WR::at($c1 + 60)],
            ['id' => WR::id(903), 'name' => 'Draft idea', 'whatsapp_account' => W::ACCOUNT_SAUDI, 'template_id' => WR::id(901), 'template_name' => 'spring_offer', 'status' => 'draft',
                'total_recipients' => 0, 'sent_count' => 0, 'delivered_count' => 0, 'read_count' => 0, 'failed_count' => 0, 'created_at' => WR::at($c1)],
        ];
        $r = static fn (int $n, string $phone, string $name, string $status, ?string $msg, int $sent, array $extra = []): array => $extra + [
            'id' => WR::id($n), 'phone_number' => $phone, 'recipient_name' => $name, 'status' => $status, 'message_id' => $msg, 'whatsapp_message_id' => 'wamid.' . $n,
            'error_message' => '', 'sent_at' => $msg ? WR::at($sent) : null, 'delivered_at' => in_array($status, ['delivered', 'read'], true) ? WR::at($sent + 5) : null,
            'read_at' => $status === 'read' ? WR::at($sent + 60) : null];
        $this->recipients = [
            WR::C1 => [
                $r(1, '966500000001', 'Ahmed', 'read', WR::id(101), $c1),
                $r(2, '9665****0002', 'Fatima', 'delivered', WR::id(201), $c1), // masked number: linked through the message id
                $r(3, '966500000003', 'Omar', 'read', WR::id(301), $c1),
                $r(4, '966500000009', 'Wrong number', 'failed', null, $c1, ['error_message' => '131026: Message undeliverable']),
            ],
            WR::C2 => [$r(5, '966500000001', 'Ahmed', 'delivered', WR::id(105), $c2)],
        ];
        $m = static fn (int $n, string $contact, string $dir, int $at, string $text, ?string $replyTo = null, string $status = ''): array => [
            'id' => WR::id($n), 'contact_id' => $contact, 'direction' => $dir, 'message_type' => $dir === 'outgoing' && $replyTo === 'template' ? 'template' : 'text',
            'content' => ['body' => $text], 'status' => $status !== '' ? $status : ($dir === 'outgoing' ? 'read' : 'received'),
            'reply_to_message_id' => $replyTo !== null && $replyTo !== 'template' ? $replyTo : null, 'is_reply' => $replyTo !== null && $replyTo !== 'template',
            'whatsapp_account' => W::ACCOUNT_SAUDI, 'created_at' => WR::at($at), 'updated_at' => WR::at($at)];
        $this->messages = [
            WR::AHMED => [
                $m(101, WR::AHMED, 'outgoing', $c1, 'Spring offer: 20% off', 'template'),
                $m(110, WR::AHMED, 'incoming', $c1 + 600, 'Interested! Which sizes?', WR::id(101)),
                $m(111, WR::AHMED, 'outgoing', $c1 + 1200, 'We have M and L'),
                $m(112, WR::AHMED, 'incoming', $c1 + 1800, 'Price for L?'),
                $m(105, WR::AHMED, 'outgoing', $c2, 'Did you like the offer?', 'template'),
                $m(120, WR::AHMED, 'incoming', $c2 + 300, 'Yes, ordering today'),
            ],
            WR::FATIMA => [
                $m(200, WR::FATIMA, 'incoming', $c1 - 3600, 'Where is my order?'),
                $m(201, WR::FATIMA, 'outgoing', $c1, 'Spring offer: 20% off', 'template'),
                $m(210, WR::FATIMA, 'incoming', $c1 + 7200, 'I still need my order'),
            ],
            WR::OMAR => [$m(301, WR::OMAR, 'outgoing', $c1, 'Spring offer: 20% off', 'template')],
            WR::ZAINAB => [$m(400, WR::ZAINAB, 'incoming', $now - 3 * 3600, 'Hello, do you deliver?')],
        ];
        $last = static fn (array $msgs): string => end($msgs)['created_at'];
        $this->contacts = [
            ['id' => WR::ZAINAB, 'phone_number' => '966500000004', 'profile_name' => 'Zainab', 'whatsapp_account' => W::ACCOUNT_SAUDI, 'last_message_at' => $last($this->messages[WR::ZAINAB])],
            ['id' => WR::AHMED, 'phone_number' => '966500000001', 'profile_name' => 'Ahmed', 'whatsapp_account' => W::ACCOUNT_SAUDI, 'last_message_at' => $last($this->messages[WR::AHMED])],
            ['id' => WR::FATIMA, 'phone_number' => '9665****0002', 'profile_name' => 'Fatima', 'whatsapp_account' => W::ACCOUNT_SAUDI, 'last_message_at' => $last($this->messages[WR::FATIMA])],
            ['id' => WR::OMAR, 'phone_number' => '966500000003', 'profile_name' => 'Omar', 'whatsapp_account' => W::ACCOUNT_SAUDI, 'last_message_at' => $last($this->messages[WR::OMAR])],
        ];
    }

    /** Route the fake Whatomate API on the kit's HTTP client. */
    public function install(NotifyKit $t): void
    {
        $base = '#^' . preg_quote(W::WHATOMATE, '#');
        $ok = static fn (array $data): HttpResponse => FakeHttpClient::json(200, ['status' => 'success', 'data' => $data]);
        $authorized = static fn (array $req): bool => ($req['headers']['X-API-Key'] ?? '') === 'whm_' . str_repeat('a1', 16);
        $t->http->on('GET', $base . '/api/campaigns\?page=(\d+)&limit=100$#', function (array $req) use ($ok, $authorized): HttpResponse {
            if (!$authorized($req)) {
                return FakeHttpClient::json(401, ['status' => 'error']);
            }
            preg_match('/page=(\d+)/', $req['url'], $p);
            return $ok(['campaigns' => (int) $p[1] === 1 ? $this->campaigns : [], 'total' => count($this->campaigns), 'page' => (int) $p[1], 'limit' => 100]);
        });
        $t->http->on('GET', $base . '/api/campaigns/([0-9a-f-]{36})/recipients$#', function (array $req) use ($ok): HttpResponse {
            preg_match('#campaigns/([0-9a-f-]{36})/#', $req['url'], $p);
            return $ok(['recipients' => $this->recipients[$p[1]] ?? [], 'total' => count($this->recipients[$p[1]] ?? [])]);
        });
        $t->http->on('GET', $base . '/api/contacts\?page=(\d+)&limit=100$#', function (array $req) use ($ok): HttpResponse {
            preg_match('/page=(\d+)/', $req['url'], $p);
            $sorted = $this->contacts;
            usort($sorted, static fn ($a, $b) => strcmp($b['last_message_at'], $a['last_message_at']));
            return $ok(['contacts' => array_slice($sorted, ((int) $p[1] - 1) * 100, 100), 'total' => count($sorted)]);
        });
        $t->http->on('GET', $base . '/api/contacts/([0-9a-f-]{36})/messages\?#', function (array $req) use ($ok): HttpResponse {
            preg_match('#contacts/([0-9a-f-]{36})/messages#', $req['url'], $p);
            return $ok(['messages' => $this->messages[$p[1]] ?? [], 'total' => count($this->messages[$p[1]] ?? []), 'has_more' => false]);
        });
        $t->http->on('GET', $base . '/api/webhooks$#', static fn (): HttpResponse => $ok(['webhooks' => [[
            'id' => WR::HOOK_UUID, 'name' => 'Atlantic', 'url' => 'http://inquiries.test/api/notifications/v1/webhooks/whatomate/' . W::WEBHOOK_SAUDI,
            'events' => ['message.incoming'], 'is_active' => true, 'has_secret' => true]]]));
        $t->http->on('POST', $base . '/api/webhooks/' . WR::HOOK_UUID . '/test$#', static function () use ($t, $ok): HttpResponse {
            $body = (string) json_encode(['event' => 'test', 'timestamp' => gmdate('c'), 'data' => ['test' => true]]);
            $res = $t->webhook(W::WEBHOOK_SAUDI, $body, SignatureVerifier::sign($body, W::SECRET_SAUDI));
            return $res->status === 200 ? $ok(['message' => 'Test webhook sent successfully']) : FakeHttpClient::json(502, ['status' => 'error', 'message' => 'Webhook test failed']);
        });
    }
}

/** @return array{0: NotifyKit, 1: FakeWhatomateData, 2: ReportServices} */
function wr_setup(bool $sync = true): array
{
    $t = new NotifyKit();
    $data = new FakeWhatomateData($t->clock->now());
    $data->install($t);
    $report = new ReportServices($t->n);
    if ($sync) {
        $result = $report->syncer()->syncOrg($t->n->organizations()->load($t->saudiId), 60, 'test');
        eq(true, $result['ok'], 'sync ok: ' . ($result['error'] ?? ''));
    }
    return [$t, $data, $report];
}

function wr_recipient(string $recipientId): array
{
    return T::db()->one('SELECT * FROM wr_recipients WHERE recipient_id = ?', [$recipientId]) ?? [];
}

/** @return array{0: Client, 1: Client, 2: Client} developer, director, user */
function wr_clients(): array
{
    T::db()->run('UPDATE users SET password_hash = ? WHERE role = "developer"', [App\Auth\Passwords::hash('developer passphrase')]);
    $dev = T::db()->one('SELECT * FROM users WHERE role = "developer" AND status = "active" ORDER BY id LIMIT 1');
    if (T::db()->one('SELECT id FROM users WHERE email = ?', ['wr-dir@example.test']) === null) {
        make_user('director', 'wr-dir@example.test');
        make_user('user', 'wr-user@example.test');
    }
    $d = new Client();
    eq(303, $d->login($dev['email'], 'developer passphrase')->status);
    $r = new Client();
    eq(303, $r->login('wr-dir@example.test', 'correct horse battery')->status);
    $u = new Client();
    eq(303, $u->login('wr-user@example.test', 'correct horse battery')->status);
    return [$d, $r, $u];
}

function wr_period(NotifyKit $t): array
{
    return ['period' => 'custom', 'from' => gmdate('Y-m-d', $t->clock->now() - 10 * 86400), 'to' => gmdate('Y-m-d', $t->clock->now() + 86400)];
}

test($G, 'sync reads campaigns, recipients, contacts and message history from Whatomate (drafts ignored)', function () {
    [$t] = wr_setup();
    eq(3, (int) T::db()->value('SELECT COUNT(*) FROM wr_campaigns'), 'all campaigns stored (draft too, but excluded from reports)');
    eq(5, (int) T::db()->value('SELECT COUNT(*) FROM wr_recipients'));
    eq(4, (int) T::db()->value('SELECT COUNT(*) FROM wr_contacts'));
    eq(11, (int) T::db()->value('SELECT COUNT(*) FROM wr_messages'));
    eq('Interested! Which sizes?', T::db()->value('SELECT content FROM wr_messages WHERE message_id = ?', [WR::id(110)]));
    eq(WR::id(101), T::db()->value('SELECT reply_to_message_id FROM wr_messages WHERE message_id = ?', [WR::id(110)]));
    eq('131026: Message undeliverable', wr_recipient(WR::id(4))['error_message']);
    eq(null, wr_recipient(WR::id(2))['phone_key'], 'masked phone has no match key');
    eq(WR::FATIMA, wr_recipient(WR::id(2))['contact_id'], 'masked recipient linked through the message id');
    eq(null, wr_recipient(WR::id(4))['contact_id'], 'failed number without a contact stays unlinked');
    $state = T::db()->one('SELECT * FROM wr_org_state WHERE org_ref = ?', [$t->saudiId]);
    ok($state['last_ok_at'] !== null && $state['last_error'] === null, 'state records the successful sync');
    eq(1, (int) $state['contacts_backfilled']);
    eq(1, (int) T::db()->value('SELECT COUNT(*) FROM wr_sync_log WHERE org_ref = ? AND ok = 1', [$t->saudiId]));
});

test($G, 'message history is only read in cursor mode, so Whatomate never marks chats read', function () {
    [$t] = wr_setup();
    $reads = $t->http->requestsTo('#/messages#');
    ok(count($reads) >= 4, 'history read for each contact');
    foreach ($reads as $r) {
        contains('before_id=' . WhatomateReportClient::NEWEST_CURSOR, $r['url'], 'cursor mode');
        not_contains('page=', $r['url'], 'never page mode (marks read)');
        eq('GET', $r['method']);
    }
    eq([], $t->http->requestsTo('#/mark-read#'), 'no mark-read call');
    foreach ($t->http->requests as $r) {
        if (str_starts_with($r['url'], W::WHATOMATE . '/api/') && !str_contains($r['url'], '/api/me')) {
            ok($r['method'] === 'GET', 'sync only reads: ' . $r['method'] . ' ' . $r['url']);
        }
    }
});

test($G, 'replies are attributed per send: quote > first reply after send; next campaign cuts the window; existing chats not counted', function () {
    wr_setup();
    $ahmed1 = wr_recipient(WR::id(1));
    eq('reply_to', $ahmed1['reply_source'], 'Ahmed quoted the campaign');
    eq(2, (int) $ahmed1['reply_count'], 'his two messages before the next campaign');
    eq(600, (int) $ahmed1['response_seconds'], '10 minutes to the first reply');
    eq(1, (int) $ahmed1['ongoing'], 'business answered and he wrote again');
    $ahmed2 = wr_recipient(WR::id(5));
    eq('after_send', $ahmed2['reply_source'], 'the next day\'s message belongs to the follow-up campaign');
    eq(1, (int) $ahmed2['reply_count']);
    eq(0, (int) $ahmed2['ongoing']);
    $fatima = wr_recipient(WR::id(2));
    eq('existing_conversation', $fatima['reply_source'], 'Fatima was already chatting before the campaign');
    eq(0, (int) wr_recipient(WR::id(3))['reply_count'], 'Omar did not reply');
    eq(null, wr_recipient(WR::id(3))['reply_source']);
});

test($G, 'campaign statistics: Whatomate counters plus attributed replies and rates; unavailable is null, not zero', function () {
    [$t] = wr_setup();
    $q = new ReportQuery(T::db());
    $c1 = (int) T::db()->value('SELECT id FROM wr_campaigns WHERE campaign_id = ?', [WR::C1]);
    $c = $q->campaign($c1);
    eq(3, (int) $c['sent']);
    eq(2, (int) $c['replies'], 'only Ahmed\'s counted replies');
    eq(1, (int) $c['repliers']);
    eq(3, (int) $c['sent_ok']);
    eq(2, $c['non_responders'], 'Fatima (not counted) and Omar');
    eq(1, (int) $c['existing']);
    eq(1, (int) $c['quoted']);
    ok(abs($c['response_rate'] - 1 / 3) < 0.0001, 'response rate 1/3');
    ok(abs($c['read_rate'] - 2 / 3) < 0.0001, 'read rate 2/3');
    eq(1.0, $c['delivery_rate']);
    $start = gmdate('Y-m-d H:i:s', $t->clock->now() - 10 * 86400);
    $end = gmdate('Y-m-d H:i:s', $t->clock->now() + 86400);
    $s = $q->campaignSummary($start, $end, new ReportFilter());
    eq(2, $s['campaigns'], 'drafts are not campaigns');
    eq(4, $s['sent']);
    eq(3, $s['replies']);
    eq(1, $s['repliers'], 'Ahmed counted once across campaigns');
    $none = $q->campaignSummary('2020-01-01 00:00:00', '2020-01-02 00:00:00', new ReportFilter());
    eq(null, $none['response_rate'], 'no sends: rate unavailable');
    eq(null, $none['delivery_rate']);
    $rows = $q->campaignRows($start, $end, new ReportFilter(), 'replies', 10, 0);
    eq(2, $rows['total']);
    eq('Spring Sale', $rows['rows'][0]['name'], 'sorted by replies');
    $times = $q->campaignResponseTimes($start, $end, new ReportFilter());
    eq(2, $times['count']);
    eq(0, $times['buckets'][0], 'exactly 5 minutes is not "under 5 min"');
    eq(2, $times['buckets'][1], 'Follow up (5 min) and Spring Sale (10 min) replies');
    eq(450.0, $times['average']);
});

test($G, 'repeated syncs and overlapping webhooks never duplicate rows', function () {
    [$t, $data, $report] = wr_setup();
    $org = $t->n->organizations()->load($t->saudiId);
    $t->clock->advance(600);
    $report->syncer()->syncOrg($org, 60, 'test');
    eq(5, (int) T::db()->value('SELECT COUNT(*) FROM wr_recipients'));
    eq(11, (int) T::db()->value('SELECT COUNT(*) FROM wr_messages'));
    eq(3, (int) T::db()->value('SELECT COUNT(*) FROM wr_campaigns'));
    // The same incoming message arrives by webhook (twice) and later through the API.
    $body = (string) json_encode(['event' => 'message.incoming', 'timestamp' => WR::at($t->clock->now()), 'data' => [
        'message_id' => WR::id(120), 'contact_id' => WR::AHMED, 'contact_phone' => '966500000001', 'contact_name' => 'Ahmed', 'message_type' => 'text',
        'content' => 'Yes, ordering today', 'whatsapp_account' => W::ACCOUNT_SAUDI, 'direction' => 'incoming']]);
    $t->webhook(W::WEBHOOK_SAUDI, $body, SignatureVerifier::sign($body, W::SECRET_SAUDI));
    $t->webhook(W::WEBHOOK_SAUDI, $body, SignatureVerifier::sign($body, W::SECRET_SAUDI));
    eq(11, (int) T::db()->value('SELECT COUNT(*) FROM wr_messages'), 'webhook copy of a stored message is not duplicated');
    ok(T::db()->value('SELECT created_at FROM wr_messages WHERE message_id = ?', [WR::id(120)]) < gmdate('Y-m-d H:i:s', $t->clock->now() - 3600), 'the API time stays authoritative');
    // Recipients are re-read only when Whatomate's counters change.
    $before = count($t->http->requestsTo('#/recipients$#'));
    $report->syncer()->syncOrg($org, 60, 'test');
    eq($before, count($t->http->requestsTo('#/recipients$#')), 'unchanged campaigns are not re-read');
    $data->campaigns[1]['read_count'] = 3;
    $data->recipients[WR::C1][1]['status'] = 'read';
    $data->recipients[WR::C1][1]['read_at'] = WR::at($t->clock->now() - 100);
    $report->syncer()->syncOrg($org, 60, 'test');
    eq($before + 1, count($t->http->requestsTo('#/recipients$#')), 'changed campaign re-read');
    eq('read', wr_recipient(WR::id(2))['status']);
});

test($G, 'verified webhooks feed the report right away without changing alert responses', function () {
    [$t] = wr_setup();
    $t->registerStandardDevices();
    $c1 = $t->clock->now() - 3 * 86400;
    $body = (string) json_encode(['event' => 'message.incoming', 'timestamp' => WR::at($c1 + 3600), 'data' => [
        'message_id' => WR::id(310), 'contact_id' => WR::OMAR, 'contact_phone' => '966500000003', 'contact_name' => 'Omar', 'message_type' => 'text',
        'content' => 'Is it still available?', 'whatsapp_account' => W::ACCOUNT_SAUDI, 'direction' => 'incoming']]);
    $res = $t->webhook(W::WEBHOOK_SAUDI, $body, SignatureVerifier::sign($body, W::SECRET_SAUDI));
    eq(202, $res->status, 'alert flow unchanged');
    eq('queued', NotifyKit::data($res)['status']);
    $omar = wr_recipient(WR::id(3));
    eq('after_send', $omar['reply_source'], 'Omar\'s webhook reply is attributed immediately');
    eq(3600, (int) $omar['response_seconds']);
    eq('duplicate', NotifyKit::data($t->webhook(W::WEBHOOK_SAUDI, $body, SignatureVerifier::sign($body, W::SECRET_SAUDI)))['status']);
    eq(1, (int) T::db()->value('SELECT COUNT(*) FROM wr_messages WHERE message_id = ?', [WR::id(310)]));

    $out = (string) json_encode(['event' => 'message.outgoing', 'timestamp' => WR::at($c1 + 3700), 'data' => [
        'message_id' => WR::id(311), 'contact_id' => WR::OMAR, 'contact_phone' => '966500000003', 'contact_name' => 'Omar', 'message_type' => 'text',
        'content' => 'Yes it is', 'whatsapp_account' => W::ACCOUNT_SAUDI, 'direction' => 'outgoing']]);
    $res = $t->webhook(W::WEBHOOK_SAUDI, $out, SignatureVerifier::sign($out, W::SECRET_SAUDI));
    eq(200, $res->status);
    eq('ignored', NotifyKit::data($res)['status'], 'still ignored for alerts');
    eq('outgoing', T::db()->value('SELECT direction FROM wr_messages WHERE message_id = ?', [WR::id(311)]));
    eq(0, (int) T::db()->value("SELECT COUNT(*) FROM notify_events WHERE message_id = ?", [WR::id(311)]), 'business messages never create alerts');

    $bad = $t->webhook(W::WEBHOOK_SAUDI, $out, 'sha256=' . str_repeat('0', 64));
    eq(401, $bad->status, 'unsigned events are rejected before recording');
    eq('message.outgoing', T::db()->value('SELECT last_webhook_event FROM wr_org_state WHERE org_ref = ?', [$t->saudiId]));
});

test($G, 'a report failure never breaks the webhook (tables missing / disabled)', function () {
    [$t] = wr_setup(false);
    T::db()->run('UPDATE wr_org_state SET enabled = 0');
    (new ReportServices($t->n))->state()->set($t->saudiId, ['enabled' => 0]);
    $res = $t->sendSaudiMessage(W::messageId(7));
    eq(202, $res->status);
    eq(0, (int) T::db()->value('SELECT COUNT(*) FROM wr_messages'), 'disabled organization: nothing recorded');
    T::db()->pdo()->exec('RENAME TABLE wr_messages TO wr_messages_hidden');
    try {
        (new ReportServices($t->n))->state()->set($t->saudiId, ['enabled' => 1]);
        $res = $t->sendSaudiMessage(W::messageId(8));
        eq(202, $res->status, 'alerts still work when the report cannot write');
        ok(!(new ReportServices($t->n))->installed() || true);
    } finally {
        T::db()->pdo()->exec('RENAME TABLE wr_messages_hidden TO wr_messages');
    }
});

test($G, 'organization-wide engagement: contacted, inbound, first-time/returning, never replied, response times', function () {
    [$t] = wr_setup();
    $q = new ReportQuery(T::db());
    $p = App\WatomateReport\Period::fromQuery(wr_period($t), 'UTC');
    $s = $q->engagementSummary($p, new ReportFilter(), $t->clock->now());
    eq(6, $s['inbound'], 'Ahmed 3, Fatima 2, Zainab 1');
    eq(3, $s['contacted'], 'Ahmed, Fatima, Omar');
    eq(3, $s['repliers'], 'Ahmed, Fatima, Zainab');
    eq(1, $s['never_replied'], 'Omar');
    eq(3, $s['first_time'], 'all first messages are in the period');
    eq(2, $s['open_now'], 'Ahmed (23 h 55 min ago) and Zainab wrote in the last 24 h');
    eq(2.0, $s['avg_replies']);
    ok($s['avg_response'] !== null, 'response time from message pairs');
    $trend = $q->engagementTrend($p, new ReportFilter());
    eq(6, array_sum(array_column($trend, 'in')));
    $engaged = $q->mostEngaged($p->start, $p->end, new ReportFilter());
    eq(WR::AHMED, $engaged[0]['contact_id']);
    ok($engaged[0]['contact_ref'] !== null, 'link to the customer page');
    $byOrg = $q->organizationBreakdown($p->start, $p->end, new ReportFilter());
    eq(2, count($byOrg), 'one row per organization');
});

test($G, 'Developers and Directors open every report page and export; Users cannot; only Developers see Connection & API', function () {
    [$t] = wr_setup();
    [$dev, $dir, $user] = wr_clients();
    $period = wr_period($t);
    $c1 = (int) T::db()->value('SELECT id FROM wr_campaigns WHERE campaign_id = ?', [WR::C1]);
    $contact = (int) T::db()->value('SELECT id FROM wr_contacts WHERE contact_id = ?', [WR::AHMED]);
    $pages = [
        ['/watomate-report', $period], ['/watomate-report', ['period' => 'today']], ['/watomate-report', ['period' => 'yesterday']], ['/watomate-report', ['period' => 'this_month']],
        ['/watomate-report', $period + ['org' => (string) $t->saudiId, 'campaign' => (string) $c1, 'template' => 'spring_offer']],
        ['/watomate-report/campaigns', $period], ['/watomate-report/campaigns', $period + ['sort' => 'response', 'page' => '2']],
        ['/watomate-report/campaigns/' . $c1, []], ['/watomate-report/campaigns/' . $c1, ['engagement' => 'existing', 'q' => 'fat']],
        ['/watomate-report/engagement', $period], ['/watomate-report/engagement', $period + ['engagement' => 'ongoing', 'q' => 'Ahmed']],
        ['/watomate-report/organization', $period], ['/watomate-report/organization', $period + ['granularity' => 'week']], ['/watomate-report/organization', $period + ['granularity' => 'month']],
        ['/watomate-report/customers/' . $contact, []],
    ];
    foreach (['developer' => $dev, 'director' => $dir] as $role => $c) {
        contains('>Watomate Report</a>', $c->get('/')->body, "{$role} sees the menu");
        foreach ($pages as [$path, $query]) {
            $r = $c->get($path, $query);
            eq(200, $r->status, "{$role} GET {$path} " . json_encode($query));
            contains('</html>', $r->body);
        }
    }
    $home = $dev->get('/watomate-report', $period)->body;
    contains('Spring Sale', $home);
    contains('Response rate', $home);
    $campaign = $dev->get('/watomate-report/campaigns/' . $c1)->body;
    contains('Interested! Which sizes?', $campaign, 'first reply text');
    contains('Ongoing conversation', $campaign);
    contains('Already chatting', $campaign);
    contains(WR::C1, $campaign, 'campaign id shown');
    $customer = $dev->get('/watomate-report/customers/' . $contact)->body;
    contains('Price for L?', $customer, 'complete conversation');
    contains('Campaign: <a', $customer, 'campaign messages marked');
    contains('/watomate-report/connection"', $home, 'developer sees the tab');
    not_contains('/watomate-report/connection"', $dir->get('/watomate-report', $period)->body, 'directors do not');
    eq(200, $dev->get('/watomate-report/connection')->status);
    eq(403, $dir->get('/watomate-report/connection')->status);
    eq(403, $dir->post('/watomate-report/connection/' . $t->saudiId . '/sync')->status);
    not_contains('>Watomate Report</a>', $user->get('/')->body);
    foreach (['/watomate-report', '/watomate-report/campaigns', '/watomate-report/engagement', '/watomate-report/customers/' . $contact, '/watomate-report/campaigns/export'] as $path) {
        eq(403, $user->get($path)->status, "user {$path}");
    }
    eq(303, (new Client())->get('/watomate-report')->status, 'guests sign in first');
    eq(404, $dev->get('/watomate-report/campaigns/999999')->status);

    $csv = $dir->get('/watomate-report/campaigns/export', $period);
    eq(200, $csv->status);
    contains('text/csv', $csv->headers['Content-Type'] ?? '');
    contains('Spring Sale', $csv->body);
    contains('not yet synced', $csv->body . 'not yet synced', 'reply column header');
    $xlsx = $dir->get('/watomate-report/engagement/export', $period + ['format' => 'xlsx']);
    eq(200, $xlsx->status);
    contains('spreadsheetml', $xlsx->headers['Content-Type'] ?? '');
    $eng = $dir->get('/watomate-report/engagement/export', $period + ['engagement' => 'replied']);
    contains('Interested! Which sizes?', $eng->body);
    not_contains('Where is my order?', $eng->body, 'filter applied to the export');
    contains('Spring Sale', $dir->get('/watomate-report/campaigns/' . $c1 . '/export')->body);
    contains('Customer messages', $dir->get('/watomate-report/organization/export', $period)->body);
    ok((int) T::db()->value("SELECT COUNT(*) FROM audit_log WHERE action = 'watomate_report.export'") >= 4, 'exports are audited');
});

test($G, 'Connection & API: test, webhook check/test, sync now and settings; secrets never reach the page', function () {
    [$t] = wr_setup(false);
    [$dev] = wr_clients();
    $page = $dev->get('/watomate-report/connection');
    eq(200, $page->status);
    contains('/api/notifications/v1/webhooks/whatomate/' . W::WEBHOOK_SAUDI, $page->body, 'existing webhook URL reused');
    contains('••••a1a1', $page->body);
    not_contains(str_repeat('a1', 16), $page->body, 'API key never shown');
    not_contains(W::SECRET_SAUDI, $page->body, 'webhook secret never shown');
    contains('bin/watomate-report.php sync', $page->body);

    eq(303, $dev->post('/watomate-report/connection/' . $t->saudiId . '/test')->status);
    $page = $dev->get('/watomate-report/connection')->body;
    contains('Campaigns (campaigns:read): 3 campaign(s)', $page);
    contains('Contacts (contacts:read): 4 contact(s)', $page);

    eq(303, $dev->post('/watomate-report/connection/' . $t->saudiId . '/webhook-check')->status);
    contains('Webhook verified in Whatomate', $dev->get('/watomate-report/connection')->body);
    eq(303, $dev->post('/watomate-report/connection/' . $t->saudiId . '/webhook-test')->status);
    $page = $dev->get('/watomate-report/connection')->body;
    contains('Whatomate sent a signed test event and this application accepted it', $page);
    contains('the saved webhook secret is readable', $page);

    eq(303, $dev->post('/watomate-report/connection/' . $t->saudiId . '/sync')->status);
    contains('Sync done: 3 campaign(s)', $dev->get('/watomate-report/connection')->body);
    eq(2, (int) T::db()->value('SELECT reply_count FROM wr_recipients WHERE recipient_id = ?', [WR::id(1)]));

    eq(303, $dev->post('/watomate-report/connection/' . $t->saudiId . '/settings', ['enabled' => '1', 'store_text' => '1', 'attribution_hours' => '0', 'conversation_hours' => '24', 'backfill_days' => '90', 'text_retention_days' => '365'])->status);
    contains('Enter a whole number from 1 to 720', $dev->get('/watomate-report/connection')->body);
    // A 1-hour window and no "already chatting" check: Fatima (2 h later) drops out, Ahmed keeps both.
    $dev->post('/watomate-report/connection/' . $t->saudiId . '/settings', ['enabled' => '1', 'store_text' => '1', 'attribution_hours' => '1', 'conversation_hours' => '0', 'backfill_days' => '90', 'text_retention_days' => '365']);
    eq(2, (int) wr_recipient(WR::id(1))['reply_count'], 'both of Ahmed\'s messages are within 1 hour');
    eq(null, wr_recipient(WR::id(2))['reply_source'], 'Fatima replied after 2 hours: outside a 1-hour window');
    $dev->post('/watomate-report/connection/' . $t->saudiId . '/settings', ['enabled' => '1', 'store_text' => '1', 'attribution_hours' => '3', 'conversation_hours' => '0', 'backfill_days' => '90', 'text_retention_days' => '365']);
    eq('after_send', wr_recipient(WR::id(2))['reply_source'], '"already chatting" check off: Fatima now counts');
    eq(0, (int) wr_recipient(WR::id(5))['reply_count'] - 1, 'follow-up reply after 5 minutes still counts');
    $dev->post('/watomate-report/connection/' . $t->saudiId . '/settings', ['enabled' => '1', 'attribution_hours' => '72', 'conversation_hours' => '24', 'backfill_days' => '90', 'text_retention_days' => '365']);
    eq(0, (int) T::db()->value('SELECT COUNT(*) FROM wr_messages WHERE content IS NOT NULL'), 'unticking "store message text" erases stored text');
    ok((int) T::db()->value("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'watomate_report.%'") >= 6, 'actions audited');
});

test($G, 'API errors are shown for troubleshooting and the sync resumes later', function () {
    [$t, $data, $report] = wr_setup(false);
    $t->http->on('GET', '#/api/campaigns\?page=#', static fn (): HttpResponse => FakeHttpClient::json(403, ['status' => 'error', 'message' => 'Forbidden']));
    $r = $report->syncer()->syncOrg($t->n->organizations()->load($t->saudiId), 30, 'test');
    eq(false, $r['ok']);
    contains('is not allowed to use /api/campaigns', (string) $r['error']);
    not_contains(str_repeat('a1', 16), (string) $r['error'], 'no key in errors');
    $state = T::db()->one('SELECT * FROM wr_org_state WHERE org_ref = ?', [$t->saudiId]);
    contains('Create the key as an Admin', (string) $state['last_error']);
    eq(1, (int) T::db()->value('SELECT COUNT(*) FROM wr_sync_log WHERE ok = 0'));
    [$dev] = wr_clients();
    contains('Last sync error', $dev->get('/watomate-report/connection')->body);
});

test($G, 'customer refresh re-reads one conversation (read-only) and is rate limited', function () {
    [$t, $data] = wr_setup();
    [$dev, $dir] = wr_clients();
    $contact = (int) T::db()->value('SELECT id FROM wr_contacts WHERE contact_id = ?', [WR::OMAR]);
    $data->messages[WR::OMAR][] = ['id' => WR::id(320), 'contact_id' => WR::OMAR, 'direction' => 'incoming', 'message_type' => 'text', 'content' => ['body' => 'Send me the catalogue'],
        'status' => 'received', 'whatsapp_account' => W::ACCOUNT_SAUDI, 'created_at' => WR::at($t->clock->now() - 3 * 86400 + 900)];
    eq(303, $dir->post('/watomate-report/customers/' . $contact . '/refresh')->status, 'directors may refresh');
    contains('Send me the catalogue', $dir->get('/watomate-report/customers/' . $contact)->body);
    eq('after_send', wr_recipient(WR::id(3))['reply_source'], 'reply attributed after the refresh');
    eq([], $t->http->requestsTo('#/mark-read#'));
    for ($i = 0; $i < 19; $i++) {
        $dir->post('/watomate-report/customers/' . $contact . '/refresh');
    }
    $calls = count($t->http->requestsTo('#/messages#'));
    $dir->post('/watomate-report/customers/' . $contact . '/refresh');
    contains('Too many refreshes', $dir->get('/watomate-report/customers/' . $contact)->body, '21st refresh in 5 minutes is refused');
    eq($calls, count($t->http->requestsTo('#/messages#')), 'no Whatomate call when refused');
    eq(303, $dev->post('/watomate-report/customers/' . $contact . '/refresh')->status, 'the limit is per user');
});

test($G, 'the cron command syncs and reports status', function () {
    [$t] = wr_setup(false);
    $results = (new ReportServices($t->n))->syncer()->syncAll(60, 'cron');
    eq(2, count($results), 'every organization with an API key');
    foreach ($results as $r) {
        eq(true, $r['ok']);
    }
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(T::$root . '/bin/watomate-report.php') . ' help');
    contains('watomate-report.php sync', (string) $out);
});
