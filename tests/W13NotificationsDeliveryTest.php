<?php

declare(strict_types=1);

require_once __DIR__ . '/notify_kit.php';

use App\Notifications\Net\HttpResponse;
use App\Notifications\Net\TransportException;

$G = 'Notifications 4 / Who is alerted, retries, Expo errors, cron';

test($G, 'a Saudi message alerts Sara (both devices) and Omar, never Ali or Mona; a UAE message alerts Sara and Ali', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $t->sendSaudiMessage(W::messageId(1));
    $t->work();
    $tokens = $t->pushedTokens();
    foreach (['saraphone', 'saratablet', 'omarphone'] as $l) {
        contains_value(W::token($l), $tokens, $l);
    }
    not_contains_value(W::token('aliphone'), $tokens, 'Ali is not in Saudi');
    not_contains_value(W::token('monaphone'), $tokens, 'Mona lacks contacts:read and is not assigned');
    eq(3, count($tokens));

    $t->pushed = [];
    $t->sendUaeMessage(W::messageId(2));
    $t->work();
    eq([W::token('aliphone'), W::token('saraphone'), W::token('saratablet')], $t->pushedTokens());
});

test($G, 'the alert carries organization and sender, and only routing identifiers in its data', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $t->sendSaudiMessage(W::messageId(3));
    $t->work();
    $m = $t->pushed[0];
    eq('Saudi Sales · Ahmed', $m['title']);
    eq('Is this item available?', $m['body']);
    eq('messages_v2', $m['channelId']);
    eq('high', $m['priority']);
    eq('chat_message', $m['categoryId']);
    eq(['type', 'v', 'orgId', 'contactId', 'messageId', 'account', 'eventId', 'uh'], array_keys($m['data']));
    eq(W::ORG_SAUDI, $m['data']['orgId']);
    eq(W::ACCOUNT_SAUDI, $m['data']['account']);
    not_contains('966500000001', (string) json_encode($m));
    ok(strlen((string) json_encode($m)) < 4096);
});

test($G, 'an assigned agent without contacts:read is alerted for their chat; inactive members never are', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $t->directory->owners[W::CONTACT_AHMED] = [W::MONA];
    $t->sendSaudiMessage(W::messageId(4));
    $t->work();
    contains_value(W::token('monaphone'), $t->pushedTokens());
});

test($G, 'previews off (per phone or per organization) send neutral text; Whatomate masking is honoured', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $t->register('access-omar', 'install-omar-phone-01', W::token('omarphone'), ['preview_enabled' => false]);
    $t->directory->mask[W::ORG_SAUDI] = true;
    $t->sendSaudiMessage(W::messageId(9), ['name' => '+966 50 000 0001']);
    $t->work();
    $omar = array_values(array_filter($t->pushed, static fn (array $m): bool => $m['to'] === W::token('omarphone')))[0];
    eq('Atlantic Chat', $omar['title']);
    eq('New message in Atlantic Chat', $omar['body']);
    $sara = array_values(array_filter($t->pushed, static fn (array $m): bool => $m['to'] === W::token('saraphone')))[0];
    eq('Saudi Sales · ************0001', $sara['title']);

    $t->pushed = [];
    $t->n->organizations()->updateSettings($t->saudiId, ['name' => 'Saudi Sales', 'preview' => 'never', 'mask_phone_numbers' => 'auto', 'whatsapp_accounts' => []]);
    $t->sendSaudiMessage(W::messageId(10));
    $t->work();
    foreach ($t->pushed as $m) {
        eq('New message in Atlantic Chat', $m['body']);
    }
});

test($G, 'deliveries move from queued to Expo-accepted to platform-accepted via receipts', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $t->sendSaudiMessage(W::messageId(6));
    $t->work();
    $d = $t->deliveryFor('install-omar-phone-01');
    eq('accepted_expo', $d['state']);
    $t->work();
    eq(0, count($t->http->requestsTo('#getReceipts#')), 'not before RECEIPT_CHECK_DELAY_SECONDS');
    $t->receipts[(string) $d['expo_ticket_id']] = ['status' => 'ok'];
    $t->clock->advance(901);
    $t->work();
    eq('accepted_platform', $t->deliveryFor('install-omar-phone-01')['state']);
});

test($G, 'removal from the organization, logout or a new user on the phone while queued suppresses the alert', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $calls = 0;
    $t->http->on('POST', '#/push/send$#', function (array $req) use (&$calls, $t): HttpResponse {
        if (++$calls === 1) {
            return FakeHttpClient::json(503, ['errors' => [['code' => 'INTERNAL_SERVER_ERROR', 'message' => 'down']]]);
        }
        $out = [];
        foreach (json_decode((string) $req['body'], true) as $m) {
            $t->pushed[] = $m;
            $out[] = ['status' => 'ok', 'id' => bin2hex(random_bytes(6))];
        }
        return FakeHttpClient::json(200, ['data' => $out]);
    });
    $t->sendSaudiMessage(W::messageId(1));
    $t->work();
    eq('retry', $t->deliveryFor('install-omar-phone-01')['state']);
    $t->directory->removeMember(W::ORG_SAUDI, W::OMAR);
    $t->request('DELETE', '/v1/devices/install-sara-tablet-1', ['Authorization' => 'Bearer access-sara']);
    $t->register('access-ali', 'install-mona-phone-01', W::token('monaphone'));
    $t->forgetDirectoryCache();
    $t->clock->advance(400);
    $t->work();
    eq('not_eligible', $t->deliveryFor('install-omar-phone-01')['error_code']);
    eq('suppressed', $t->deliveryFor('install-omar-phone-01')['state']);
    eq('device_inactive', $t->deliveryFor('install-sara-tablet-1')['error_code']);
    eq([W::token('saraphone')], $t->pushedTokens());
});

test($G, 'when Whatomate cannot confirm who may see a chat, nothing is sent blind', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $t->directory->failing = true;
    $t->sendSaudiMessage(W::messageId(4));
    for ($i = 0; $i < 8; $i++) {
        $t->work();
        $t->clock->advance(400);
    }
    eq([], $t->pushed);
    ok(in_array(T::db()->value('SELECT state FROM notify_events'), ['failed', 'expired'], true));
    eq(0, (int) T::db()->value('SELECT COUNT(*) FROM notify_deliveries'));
});

test($G, 'stale alerts are not sent after an outage', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $t->sendSaudiMessage(W::messageId(6));
    $t->clock->advance(3600);
    $t->work();
    eq([], $t->pushed);
    eq('expired', T::db()->value('SELECT state FROM notify_events'));
});

test($G, 'DeviceNotRegistered deactivates the phone; credential errors are reported once per project', function () {
    $t = new NotifyKit();
    $t->register('access-omar', 'install-omar-phone-01', W::token('omarphone'));
    $t->ticketFor = static fn (): array => ['status' => 'error', 'message' => 'not registered', 'details' => ['error' => 'DeviceNotRegistered']];
    $t->sendSaudiMessage(W::messageId(1));
    $t->work();
    eq('failed', $t->deliveryFor('install-omar-phone-01')['state']);
    $dev = T::db()->one("SELECT active, deactivated_reason FROM notify_devices WHERE installation_id = 'install-omar-phone-01'");
    eq([0, 'device_not_registered'], [(int) $dev['active'], $dev['deactivated_reason']]);

    $t2 = new NotifyKit();
    $t2->register('access-omar', 'install-omar-phone-01', W::token('omarphone'));
    $t2->sendSaudiMessage(W::messageId(4));
    $t2->work();
    $ticket = (string) $t2->deliveryFor('install-omar-phone-01')['expo_ticket_id'];
    $t2->receipts[$ticket] = ['status' => 'error', 'message' => 'FCM server key invalid', 'details' => ['error' => 'InvalidCredentials']];
    $t2->clock->advance(901);
    $t2->work();
    $issues = $t2->n->providerIssues()->open();
    eq(1, count($issues));
    eq(['InvalidCredentials', W::PROJECT_ID], [$issues[0]['code'], $issues[0]['scope']]);
    eq(1, (int) T::db()->value("SELECT active FROM notify_devices WHERE installation_id = 'install-omar-phone-01'"), 'the phone itself is fine');
    $t2->n->runtime()->set(App\Notifications\Worker\Runner::LAST_CRON, '1', $t2->clock->now());
    eq('attention_required', NotifyKit::data($t2->request('GET', '/v1/health'))['push_credentials']);
});

test($G, 'rate limits honour Retry-After; uncertain sends are retried at most once; connect failures are retried safely', function () {
    $t = new NotifyKit();
    $t->register('access-omar', 'install-omar-phone-01', W::token('omarphone'));
    $t->http->on('POST', '#/push/send$#', static fn (): HttpResponse => FakeHttpClient::json(429, ['errors' => [['code' => 'TOO_MANY_REQUESTS', 'message' => 'slow down']]], ['retry-after' => '120']));
    $t->sendSaudiMessage(W::messageId(6));
    $t->work();
    $d = $t->deliveryFor('install-omar-phone-01');
    eq('retry', $d['state']);
    ok((int) $d['next_attempt_at'] >= $t->clock->now() + 120);
    for ($i = 0; $i < 10; $i++) {
        $t->clock->advance(130);
        $t->work();
    }
    eq('failed', $t->deliveryFor('install-omar-phone-01')['state']);
    ok((int) $t->deliveryFor('install-omar-phone-01')['attempts'] <= 6);

    $u = new NotifyKit();
    $u->register('access-omar', 'install-omar-phone-01', W::token('omarphone'));
    $u->http->on('POST', '#/push/send$#', static function (): never {
        throw new TransportException('timeout after upload', true, true);
    });
    $u->sendSaudiMessage(W::messageId(8));
    $u->work();
    eq('retry', $u->deliveryFor('install-omar-phone-01')['state']);
    $u->clock->advance(60);
    $u->work();
    eq('unknown', $u->deliveryFor('install-omar-phone-01')['state']);
    eq(2, count($u->http->requestsTo('#/push/send$#')));

    $c = new NotifyKit();
    $c->register('access-omar', 'install-omar-phone-01', W::token('omarphone'));
    $calls = 0;
    $c->http->on('POST', '#/push/send$#', static function () use (&$calls): HttpResponse {
        if (++$calls === 1) {
            throw new TransportException('could not resolve host', false);
        }
        return FakeHttpClient::json(200, ['data' => [['status' => 'ok', 'id' => 'tk-1']]]);
    });
    $c->sendSaudiMessage(W::messageId(9));
    $c->work();
    $c->clock->advance(60);
    $c->work();
    eq('accepted_expo', $c->deliveryFor('install-omar-phone-01')['state']);
});

test($G, 'the Expo access token is sent when configured and large bodies are gzipped', function () {
    $t = new NotifyKit(['EXPO_ACCESS_TOKEN' => 'expo-access-token-123']);
    $t->registerStandardDevices();
    $t->sendSaudiMessage(W::messageId(10));
    $t->work();
    $req = $t->http->requestsTo('#/push/send$#')[0];
    eq('Bearer expo-access-token-123', $req['headers']['Authorization']);
    eq('gzip', $req['headers']['Content-Encoding']);
});

test($G, 'two concurrent runs never claim the same delivery and expired leases are reclaimed (MySQL, no SKIP LOCKED)', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    for ($i = 1; $i <= 4; $i++) {
        $t->sendSaudiMessage(W::messageId($i));
    }
    $t->n->fanOut()->process('fanout', 100);
    eq(12, (int) T::db()->value("SELECT COUNT(*) FROM notify_deliveries WHERE state = 'queued'"));
    $repo = $t->n->deliveries();
    $now = $t->clock->now();
    $a = array_column($repo->claimDue('worker-a', $now, 60, 7), 'id');
    $b = array_column($repo->claimDue('worker-b', $now, 60, 100), 'id');
    eq(7, count($a));
    eq(5, count($b));
    eq([], $repo->claimDue('worker-c', $now, 60, 100));
    eq([], array_values(array_intersect($a, $b)));
    $reclaimed = array_column($repo->claimDue('worker-c', $now + 61, 60, 100), 'id');
    sort($reclaimed);
    $all = array_merge($a, $b);
    sort($all);
    eq($all, $reclaimed);
    $events = $t->n->events();
    $t->sendSaudiMessage(W::messageId(50));
    eq(1, count($events->claimDue('e1', $now, 60, 10)));
    eq(0, count($events->claimDue('e2', $now, 60, 10)));
});

test($G, 'the webhook sends alerts right after responding (no worker needed on shared hosting)', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $r = $t->sendSaudiMessage(W::messageId(77), [], true);
    eq(202, $r->status);
    eq(3, count($t->pushed), 'sent from the after-response hook');
    $off = new NotifyKit(['SEND_IMMEDIATELY' => 'false']);
    $off->registerStandardDevices();
    ok($off->sendSaudiMessage(W::messageId(78))->after === null, 'cron-only mode');
});

test($G, 'cron run: works until idle, records its run, prunes previews hourly, and refuses to overlap', function () {
    $t = new NotifyKit(['CRON_MAX_SECONDS' => '20']);
    $t->registerStandardDevices();
    $t->sendSaudiMessage(W::messageId(80));
    $r = $t->n->runner()->runFor(5);
    ok(!$r['locked']);
    eq(1, $r['events']);
    eq(3, $r['deliveries']);
    ok(is_array($r['pruned']), 'first run prunes');
    ok($t->n->runtime()->get(App\Notifications\Worker\Runner::LAST_CRON) !== null);
    $t->clock->advance(7300);
    $t->n->runner()->runFor(5);
    eq(null, T::db()->value('SELECT preview_json FROM notify_events'), 'previews erased after NOTIFY_PREVIEW_RETENTION_SECONDS');

    $other = T::db();
    $lock = App\Support\Database::connect(T::$app->config->get('db'));
    eq(1, (int) $lock->value("SELECT GET_LOCK('atlantic_notify_cron', 0)"));
    ok($t->n->runner()->runFor(5)['locked'], 'second cron run skips while the first holds the lock');
    $lock->value("SELECT RELEASE_LOCK('atlantic_notify_cron')");
    unset($other);
});
