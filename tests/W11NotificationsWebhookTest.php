<?php

declare(strict_types=1);

require_once __DIR__ . '/notify_kit.php';

use App\Notifications\Webhook\SignatureVerifier;

$G = 'Notifications 2 / Whatomate webhook endpoint (/api/notifications/v1/webhooks/whatomate/{id})';

test($G, 'a signed incoming message is stored durably before the 202', function () {
    $t = new NotifyKit();
    $r = $t->sendSaudiMessage(W::messageId(1));
    eq(202, $r->status);
    eq('queued', NotifyKit::data($r)['status']);
    $event = T::db()->one('SELECT * FROM notify_events');
    eq(W::ORG_SAUDI, $event['organization_id']);
    eq($t->saudiId, (int) $event['org_ref']);
    eq(W::ACCOUNT_SAUDI, $event['whatsapp_account']);
    eq('pending', $event['state']);
    ok(T::db()->value('SELECT last_event_at FROM notify_organizations WHERE id = ?', [$t->saudiId]) !== null);
});

test($G, 'a modified payload, a missing signature and another organization\'s signature are rejected', function () {
    $t = new NotifyKit();
    $body = W::incomingPayload(W::messageId(1));
    $r = $t->webhook(W::WEBHOOK_SAUDI, str_replace('Ahmed', 'Mallory', $body), SignatureVerifier::sign($body, W::SECRET_SAUDI));
    eq(401, $r->status);
    eq('invalid_signature', NotifyKit::data($r)['error']);
    eq(401, $t->webhook(W::WEBHOOK_SAUDI, $body, null)->status);
    eq(401, $t->webhook(W::WEBHOOK_SAUDI, $body, SignatureVerifier::sign($body, W::SECRET_UAE))->status, 'UAE signature on the Saudi URL');
    eq(404, $t->webhook('whk_unknown_000000000000', $body, SignatureVerifier::sign($body, W::SECRET_SAUDI))->status);
    eq(0, (int) T::db()->value('SELECT COUNT(*) FROM notify_events'));
    eq('invalid_signature', T::db()->value('SELECT last_rejected_reason FROM notify_organizations WHERE id = ?', [$t->saudiId]));
});

test($G, 'webhook retries never create a second alert; the same id on another account is a distinct message', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $first = $t->sendSaudiMessage(W::messageId(7));
    $retryBody = str_replace('2026-11-25T10:30:00.123456789Z', '2026-11-25T10:30:04.5Z', W::incomingPayload(W::messageId(7)));
    $retry = $t->webhook(W::WEBHOOK_SAUDI, $retryBody, SignatureVerifier::sign($retryBody, W::SECRET_SAUDI));
    eq(202, $first->status);
    eq(200, $retry->status);
    eq('duplicate', NotifyKit::data($retry)['status']);
    eq(1, (int) T::db()->value('SELECT COUNT(*) FROM notify_events'));
    $t->work();
    $t->sendSaudiMessage(W::messageId(7));
    $t->work();
    eq(3, count($t->pushed), 'Sara x2 + Omar, once each');
    $t->sendSaudiMessage(W::messageId(7), ['account' => 'Saudi Support']);
    eq(2, (int) T::db()->value('SELECT COUNT(*) FROM notify_events'));
});

test($G, 'Whatomate\'s test event is acknowledged without an alert; other events are ignored with 200', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $body = '{"event":"test","timestamp":"2026-11-25T10:00:00Z","data":{"message":"This is a test webhook from Whatomate","test":true,"timestamp":"2026-11-25T10:00:00Z"}}';
    $r = $t->webhook(W::WEBHOOK_UAE, $body, SignatureVerifier::sign($body, W::SECRET_UAE));
    eq(200, $r->status);
    eq('test', NotifyKit::data($r)['event']);
    ok(T::db()->value('SELECT last_test_at FROM notify_organizations WHERE id = ?', [$t->uaeId]) !== null);
    foreach (['message.sent', 'contact.created', 'transfer.created'] as $event) {
        $b = (string) json_encode(['event' => $event, 'timestamp' => '2026-11-25T10:00:00Z', 'data' => ['contact_id' => W::CONTACT_AHMED]]);
        $res = $t->webhook(W::WEBHOOK_SAUDI, $b, SignatureVerifier::sign($b, W::SECRET_SAUDI));
        eq(200, $res->status, $event);
        eq('ignored', NotifyKit::data($res)['status']);
    }
    eq(0, (int) T::db()->value('SELECT COUNT(*) FROM notify_events'));
    $t->work();
    eq([], $t->pushed);
});

test($G, 'oversized bodies are refused; media URLs are never stored', function () {
    $t = new NotifyKit(['WEBHOOK_MAX_BODY_BYTES' => '1024']);
    $big = W::incomingPayload(W::messageId(1), content: str_repeat('x', 2000));
    eq(413, $t->webhook(W::WEBHOOK_SAUDI, $big, SignatureVerifier::sign($big, W::SECRET_SAUDI))->status);
    $t2 = new NotifyKit();
    $t2->sendSaudiMessage(W::messageId(2), ['type' => 'image', 'content' => 'see photo', 'extra' => ['media_url' => '/api/media/' . W::messageId(2), 'media_mime_type' => 'image/jpeg']]);
    not_contains('/api/media/', (string) json_encode(T::db()->one('SELECT * FROM notify_events')));
});

test($G, 'accounts outside the organization\'s allow-list are ignored', function () {
    $t = new NotifyKit();
    $t->n->organizations()->updateSettings($t->saudiId, ['name' => 'Saudi Sales', 'preview' => 'allow', 'mask_phone_numbers' => 'auto', 'whatsapp_accounts' => ['Saudi Support']]);
    $r = $t->sendSaudiMessage(W::messageId(3));
    eq('ignored', NotifyKit::data($r)['status']);
    eq(0, (int) T::db()->value('SELECT COUNT(*) FROM notify_events'));
});

test($G, 'a deactivated organization\'s webhook is unknown (404)', function () {
    $t = new NotifyKit();
    $t->n->organizations()->setStatus($t->saudiId, 'inactive');
    eq(404, $t->sendSaudiMessage(W::messageId(4))->status);
});

test($G, 'logs contain no secrets, tokens, sessions, phone numbers or message text', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $t->sendSaudiMessage(W::messageId(3));
    $t->work();
    $log = (string) json_encode($t->logger->records);
    ok(count($t->logger->records) > 0, 'something was logged');
    foreach (['Is this item available?', 'ExponentPushToken[', W::SECRET_SAUDI, '966500000001', 'access-sara', 'whm_a1a1'] as $secret) {
        not_contains($secret, $log, 'log leak');
    }
});

test($G, 'not configured: endpoints answer 503 not_configured and the inquiry API is unaffected', function () {
    notify_reset();
    $r = T::$app->handle(new App\Http\Request('POST', '/api/notifications/v1/webhooks/whatomate/' . W::WEBHOOK_SAUDI, [], [], [], '{}', ['REMOTE_ADDR' => '203.0.113.9', 'HTTPS' => 'on']));
    eq(503, $r->status);
    eq('not_configured', json_decode($r->body, true)['error']);
    eq(503, T::$app->handle(new App\Http\Request('GET', '/api/notifications/v1/health', [], [], [], null, ['REMOTE_ADDR' => '203.0.113.9']))->status);
    $sub = T::$app->handle(new App\Http\Request('GET', '/api/v1/submissions', [], [], [], null, ['REMOTE_ADDR' => '203.0.113.9', 'HTTPS' => 'on']));
    eq(405, $sub->status, 'inquiry API still answers as before');
});
