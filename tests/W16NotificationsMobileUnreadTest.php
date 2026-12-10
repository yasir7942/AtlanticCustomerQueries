<?php

declare(strict_types=1);

require_once __DIR__ . '/notify_kit.php';

$G = 'Notifications 4 / Per-phone unread tracking (independent of the web)';

function unread_counts(NotifyKit $t, string $access, string $installation, string $org): array
{
    $r = $t->request('GET', "/v1/devices/{$installation}/unread?organization_id={$org}", ['Authorization' => 'Bearer ' . $access]);
    eq(200, $r->status);
    return NotifyKit::data($r);
}

test($G, 'new messages are unread on the phone; opening a chat reads only that chat on that phone', function () {
    $t = new NotifyKit();
    $t->register('access-sara', 'install-sara-phone-01', W::token('a'));
    $t->register('access-sara', 'install-sara-tablet-1', W::token('b'));
    $t->sendSaudiMessage(W::messageId(1));
    $t->sendSaudiMessage(W::messageId(2));
    $t->sendSaudiMessage(W::messageId(3), [W::CONTACT_FATIMA]);

    $d = unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI);
    eq(3, $d['total']);
    eq(2, $d['counts'][W::CONTACT_AHMED]);
    eq(1, $d['counts'][W::CONTACT_FATIMA]);

    $r = $t->request('POST', '/v1/devices/install-sara-phone-01/read', ['Authorization' => 'Bearer access-sara'], (string) json_encode(['organization_id' => W::ORG_SAUDI, 'contact_id' => W::CONTACT_AHMED]));
    eq(200, $r->status);
    $d = unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI);
    eq(1, $d['total']);
    ok(!isset($d['counts'][W::CONTACT_AHMED]));

    // The other phone is untouched, and a later message counts again.
    eq(3, unread_counts($t, 'access-sara', 'install-sara-tablet-1', W::ORG_SAUDI)['total']);
    $t->sendSaudiMessage(W::messageId(4));
    eq(1, unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI)['counts'][W::CONTACT_AHMED]);
});

test($G, 'fetching counts never marks anything read; mark-all clears this phone only; other organizations are separate', function () {
    $t = new NotifyKit();
    $t->register('access-sara', 'install-sara-phone-01', W::token('a'));
    $t->register('access-sara', 'install-sara-tablet-1', W::token('b'));
    $t->sendSaudiMessage(W::messageId(1));
    $t->sendUaeMessage(W::messageId(2));
    for ($i = 0; $i < 3; $i++) {
        eq(1, unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI)['total'], 'repeated fetches stay unread');
    }
    eq(1, unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_UAE)['total']);

    eq(200, $t->request('POST', '/v1/devices/install-sara-phone-01/read-all', ['Authorization' => 'Bearer access-sara'])->status);
    eq(0, unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI)['total']);
    eq(0, unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_UAE)['total']);
    eq(1, unread_counts($t, 'access-sara', 'install-sara-tablet-1', W::ORG_SAUDI)['total'], 'other phone keeps its unread');

    $t->sendSaudiMessage(W::messageId(3));
    eq(1, unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI)['total'], 'new message after mark-all is unread');
    eq(0, (int) T::db()->value('SELECT COUNT(*) FROM notify_events WHERE state = ?', ['read']), 'events are untouched');
});

test($G, 'only the phone owner can read or change its unread state; messages before registration are not unread', function () {
    $t = new NotifyKit();
    $t->sendSaudiMessage(W::messageId(1));
    $t->clock->advance(60);
    $t->register('access-sara', 'install-sara-phone-01', W::token('a'));
    eq(0, unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI)['total'], 'history before first registration');
    eq(403, $t->request('GET', '/v1/devices/install-sara-phone-01/unread?organization_id=' . W::ORG_SAUDI, ['Authorization' => 'Bearer access-ali'])->status);
    eq(403, $t->request('POST', '/v1/devices/install-sara-phone-01/read-all', ['Authorization' => 'Bearer access-ali'])->status);
    eq(401, $t->request('GET', '/v1/devices/install-sara-phone-01/unread?organization_id=' . W::ORG_SAUDI)->status);
    eq(422, $t->request('GET', '/v1/devices/install-sara-phone-01/unread?organization_id=x', ['Authorization' => 'Bearer access-sara'])->status);
});

test($G, 'a backup taken while phones are registered restores (generated column is not dumped) and keeps unread state', function () {
    $t = new NotifyKit();
    $t->register('access-sara', 'install-sara-phone-01', W::token('a'));
    $t->sendSaudiMessage(W::messageId(1));
    $t->request('POST', '/v1/devices/install-sara-phone-01/read', ['Authorization' => 'Bearer access-sara'], (string) json_encode(['organization_id' => W::ORG_SAUDI, 'contact_id' => W::CONTACT_AHMED]));
    $db = T::db();
    $dir = T::$root . '/storage/backups';
    $existing = glob($dir . '/inquiries-*.sql.gz') ?: [];
    $proc = proc_open([PHP_BINARY, ...php_ext_args('pdo_mysql'), T::$root . '/bin/backup.php', '--keep=50'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, T::$root, array_merge(getenv(), ['DB_NAME' => $GLOBALS['TEST_DB_NAME']]));
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    eq(0, proc_close($proc), $out);
    $new = array_values(array_diff(glob($dir . '/inquiries-*.sql.gz') ?: [], $existing));
    eq(1, count($new));
    $db->pdo()->exec((string) gzdecode((string) file_get_contents($new[0])));
    unlink($new[0]);
    eq(1, (int) $db->value('SELECT COUNT(*) FROM notify_devices'));
    eq(1, (int) $db->value('SELECT COUNT(*) FROM notify_mobile_reads'));
    eq(W::token('a'), $db->value('SELECT active_token FROM notify_devices'), 'generated column recomputed');
});

/** A Saudi customer message with a chosen Whatomate timestamp (Unix seconds). */
function saudi_message_at(NotifyKit $t, int $n, int $at): void
{
    $body = str_replace('2026-11-25T10:30:00.123456789Z', gmdate('Y-m-d\TH:i:s', $at) . '.500000000Z', W::incomingPayload(W::messageId($n)));
    eq(202, $t->webhook(W::WEBHOOK_SAUDI, $body, App\Notifications\Webhook\SignatureVerifier::sign($body, W::SECRET_SAUDI))->status);
}

function open_chat(NotifyKit $t, string $installation, string $contact, ?string $seenAt = null): void
{
    $body = ['organization_id' => W::ORG_SAUDI, 'contact_id' => $contact] + ($seenAt === null ? [] : ['seen_at' => $seenAt]);
    eq(200, $t->request('POST', "/v1/devices/{$installation}/read", ['Authorization' => 'Bearer access-sara'], (string) json_encode($body))->status);
}

test($G, 'a webhook that arrives after the chat was opened is not unread; a later message is', function () {
    $t = new NotifyKit();
    $t->register('access-sara', 'install-sara-phone-01', W::token('a'));
    $msgTime = $t->clock->now() - 10;
    // The phone showed the message (live socket) and reported the chat opened before the webhook landed.
    open_chat($t, 'install-sara-phone-01', W::CONTACT_AHMED, gmdate('Y-m-d\TH:i:s', $msgTime) . '.900Z');
    saudi_message_at($t, 1, $msgTime + 1); // webhook stamped a moment after the message, then delivered late
    eq(0, unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI)['total']);
    saudi_message_at($t, 2, $msgTime + 30); // a genuinely new message
    eq(1, unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI)['total']);
    eq(422, $t->request('POST', '/v1/devices/install-sara-phone-01/read', ['Authorization' => 'Bearer access-sara'], (string) json_encode(['organization_id' => W::ORG_SAUDI, 'contact_id' => W::CONTACT_AHMED, 'seen_at' => 'yesterday-ish']))->status);
});

test($G, 'organizations without an active webhook are reported as not tracked (the app keeps Whatomate counts)', function () {
    $t = new NotifyKit();
    $t->register('access-sara', 'install-sara-phone-01', W::token('a'));
    ok(unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI)['tracked'] === true);
    T::db()->run("UPDATE notify_organizations SET status = 'inactive' WHERE whatomate_org_id = ?", [W::ORG_SAUDI]);
    ok(unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI)['tracked'] === false);
    ok(unread_counts($t, 'access-sara', 'install-sara-phone-01', 'eeeeeeee-9999-4999-8999-000000000000')['tracked'] === false);
});

test($G, 'the migration starts phones registered before the update at zero unread', function () {
    $t = new NotifyKit();
    $t->register('access-sara', 'install-sara-phone-01', W::token('a'));
    $t->sendSaudiMessage(W::messageId(1));
    $t->sendSaudiMessage(W::messageId(2), [W::CONTACT_FATIMA]);
    eq(2, unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI)['total']);
    $sql = (string) file_get_contents(T::$root . '/database/migrations/004_mobile_unread.sql');
    preg_match('/INSERT IGNORE INTO notify_mobile_reads.*?;/s', $sql, $m);
    T::db()->pdo()->exec($m[0]);
    eq(0, unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI)['total']);
    $t->sendSaudiMessage(W::messageId(3));
    eq(1, unread_counts($t, 'access-sara', 'install-sara-phone-01', W::ORG_SAUDI)['total']);
});

test($G, 'several phones on one office network can poll without hitting the per-IP device limit', function () {
    $t = new NotifyKit();
    $t->register('access-sara', 'install-sara-phone-01', W::token('a'));
    $t->register('access-sara', 'install-sara-tablet-1', W::token('b'));
    for ($i = 0; $i < 18; $i++) {
        foreach (['install-sara-phone-01', 'install-sara-tablet-1'] as $inst) {
            eq(200, $t->request('GET', "/v1/devices/{$inst}/unread?organization_id=" . W::ORG_SAUDI, ['Authorization' => 'Bearer access-sara'])->status, "poll {$i} {$inst}");
        }
    }
});

test($G, 'deleting a phone (Developer or pruner) removes its unread cursors', function () {
    $t = new NotifyKit();
    $t->register('access-sara', 'install-sara-phone-01', W::token('a'));
    $t->sendSaudiMessage(W::messageId(1));
    open_chat($t, 'install-sara-phone-01', W::CONTACT_AHMED);
    eq(1, (int) T::db()->value('SELECT COUNT(*) FROM notify_mobile_reads'));
    $t->n->devices()->delete((int) T::db()->value('SELECT id FROM notify_devices'));
    eq(0, (int) T::db()->value('SELECT COUNT(*) FROM notify_mobile_reads'));
    T::db()->run("INSERT INTO notify_mobile_reads (installation_id, organization_id, contact_id, read_through_id, updated_at) VALUES ('gone-phone-0000001', '', '', 1, 1)");
    eq(1, $t->n->mobileReads()->pruneOrphans());
});
