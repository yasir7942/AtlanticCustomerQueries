<?php

declare(strict_types=1);

require_once __DIR__ . '/notify_kit.php';

$G = 'Notifications 3 / Phone registration (/api/notifications/v1/devices) with Whatomate sign-in';

test($G, 'registration needs a valid Whatomate session; expired sessions are 401 and Whatomate outages are 503', function () {
    $t = new NotifyKit();
    $body = (string) json_encode(['installation_id' => 'install-sara-phone-01', 'expo_push_token' => W::token('a'), 'platform' => 'android', 'expo_project_id' => W::PROJECT_ID, 'app_environment' => 'development']);
    eq(401, $t->request('POST', '/v1/devices', [], $body)->status, 'no session');
    $expired = $t->request('POST', '/v1/devices', ['Authorization' => 'Bearer expired'], $body);
    eq(401, $expired->status);
    eq('session_invalid', NotifyKit::data($expired)['error']);
    eq(401, $t->request('POST', '/v1/devices', ['Authorization' => "Bearer bad\ncookie"], $body)->status, 'malformed');
    $t->http->on('GET', '#/api/me$#', static function (): never {
        throw new App\Notifications\Net\TransportException('connection refused', false);
    });
    eq(503, $t->request('POST', '/v1/devices', ['Authorization' => 'Bearer access-sara'], $body)->status, 'outage is not a logout');
    eq(0, (int) T::db()->value('SELECT COUNT(*) FROM notify_devices'));
});

test($G, 'only the session value is forwarded, as the whm_access cookie, to the configured Whatomate', function () {
    $t = new NotifyKit();
    $t->register('access-sara', 'install-sara-phone-01', W::token('p'));
    $calls = $t->http->requestsTo('#/api/me$#');
    eq(1, count($calls));
    eq(W::WHATOMATE . '/api/me', $calls[0]['url']);
    eq('whm_access=access-sara', $calls[0]['headers']['Cookie']);
    ok(!isset($calls[0]['headers']['Authorization']), 'the Bearer header is not passed on');
});

test($G, 'the user comes from Whatomate, not from the request body; name and email are stored for the admin pages', function () {
    $t = new NotifyKit();
    $r = $t->register('access-ali', 'install-ali-phone-001', W::token('ali'), ['user_id' => W::SARA, 'organization_ids' => [W::ORG_SAUDI]]);
    eq(200, $r->status);
    eq(W::ALI, NotifyKit::data($r)['user_id']);
    $row = T::db()->one('SELECT * FROM notify_devices');
    eq(W::ALI, $row['whatomate_user_id']);
    eq('Ali Rahman', $row['whatomate_user_name']);
    eq('ali@example.test', $row['whatomate_user_email']);
    ok(!array_key_exists('organization_ids', NotifyKit::data($r)));
});

test($G, 'several phones per user, token rotation, reinstall and a shared phone', function () {
    $t = new NotifyKit();
    $t->register('access-sara', 'install-sara-phone-01', W::token('old'));
    $t->register('access-sara', 'install-sara-tablet-1', W::token('tablet'));
    eq(200, $t->register('access-sara', 'install-sara-phone-01', W::token('new'))->status);
    $rows = T::db()->all('SELECT installation_id, expo_push_token, active FROM notify_devices WHERE whatomate_user_id = ? ORDER BY installation_id', [W::SARA]);
    eq(2, count($rows));
    eq(W::token('new'), $rows[0]['expo_push_token']);
    eq([1, 1], [(int) $rows[0]['active'], (int) $rows[1]['active']]);

    // Reinstall: same push token on a new installation deactivates the old row.
    $t->register('access-sara', 'install-before-reinst', W::token('same'));
    $t->register('access-sara', 'install-after-reinsta', W::token('same'));
    $old = T::db()->one("SELECT active, deactivated_reason FROM notify_devices WHERE installation_id = 'install-before-reinst'");
    eq(0, (int) $old['active']);
    eq('token_moved', $old['deactivated_reason']);

    // Shared phone: Ali signs out, Omar signs in on the same installation.
    $t->register('access-ali', 'install-shared-phone1', W::token('shared'));
    eq(200, $t->request('DELETE', '/v1/devices/install-shared-phone1', ['Authorization' => 'Bearer access-ali'])->status);
    $rebind = $t->register('access-omar', 'install-shared-phone1', W::token('shared'));
    ok(NotifyKit::data($rebind)['rebound_from_previous_user'] === true);
    eq(W::OMAR, T::db()->value("SELECT whatomate_user_id FROM notify_devices WHERE installation_id = 'install-shared-phone1'"));
    $t->sendUaeMessage(W::messageId(30));
    $t->work();
    not_contains_value(W::token('shared'), $t->pushedTokens(), 'a UAE message must not reach the phone Omar (Saudi only) now uses');
});

test($G, 'logout works with the session or, after it expired, with the device secret; others cannot unregister', function () {
    $t = new NotifyKit();
    $secret = NotifyKit::data($t->register('access-sara', 'install-sara-phone-01', W::token('p')))['device_secret'];
    eq(403, $t->request('DELETE', '/v1/devices/install-sara-phone-01', ['Authorization' => 'Bearer access-ali'])->status, 'another user');
    eq(403, $t->request('DELETE', '/v1/devices/install-sara-phone-01', ['X-Device-Secret' => 'guess'])->status, 'wrong secret');
    $status = NotifyKit::data($t->request('GET', '/v1/devices/install-sara-phone-01', ['Authorization' => 'Bearer access-ali']));
    ok($status['bound_to_you'] === false && !isset($status['platform']), 'no details for another user');

    $r = $t->request('DELETE', '/v1/devices/install-sara-phone-01', ['Authorization' => 'Bearer expired', 'X-Device-Secret' => $secret]);
    eq(200, $r->status);
    ok(NotifyKit::data($r)['active'] === false);
    $t->register('access-sara', 'install-sara-phone-01', W::token('p'));
    eq(200, $t->request('DELETE', '/v1/devices/install-sara-phone-01', ['Authorization' => 'Bearer access-sara'])->status);
    eq(0, (int) T::db()->value('SELECT active FROM notify_devices'));
});

test($G, 'status endpoint reports the registration to its owner', function () {
    $t = new NotifyKit();
    ok(NotifyKit::data($t->request('GET', '/v1/devices/install-sara-phone-01', ['Authorization' => 'Bearer access-sara']))['registered'] === false);
    $t->register('access-sara', 'install-sara-phone-01', W::token('p'), ['preview_enabled' => false]);
    $s = NotifyKit::data($t->request('GET', '/v1/devices/install-sara-phone-01', ['Authorization' => 'Bearer access-sara']));
    ok($s['registered'] && $s['active'] && $s['bound_to_you']);
    ok($s['preview_enabled'] === false);
});

test($G, 'foreign app builds, malformed tokens and bad installation ids are rejected', function () {
    $t = new NotifyKit();
    eq('project_not_allowed', NotifyKit::data($t->register('access-sara', 'install-sara-phone-01', W::token('p'), ['expo_project_id' => 'some-other-project']))['error']);
    eq('invalid_push_token', NotifyKit::data($t->register('access-sara', 'install-sara-phone-01', 'fcm-raw-token-abc'))['error']);
    eq('invalid_platform', NotifyKit::data($t->register('access-sara', 'install-sara-phone-01', W::token('p'), ['platform' => 'web']))['error']);
    eq('invalid_installation_id', NotifyKit::data($t->register('access-sara', 'short', W::token('p')))['error']);
    eq(400, $t->request('POST', '/v1/devices', ['Authorization' => 'Bearer access-sara'], 'not json')->status);
});

test($G, 'device requests are rate limited per IP', function () {
    $t = new NotifyKit(['DEVICE_REQUESTS_PER_MINUTE' => '3']);
    fresh_window();
    T::db()->run('DELETE FROM rate_limits');
    $codes = [];
    for ($i = 0; $i < 5; $i++) {
        $codes[] = $t->request('GET', '/v1/devices/install-sara-phone-01', ['Authorization' => 'Bearer access-sara'])->status;
    }
    eq([200, 200, 200, 429, 429], $codes);
    T::db()->run('DELETE FROM rate_limits');
});

test($G, 'health endpoint reports queue state without secrets; unknown routes and methods', function () {
    $t = new NotifyKit();
    $t->n->runtime()->set(App\Notifications\Worker\Runner::LAST_CRON, '1', $t->clock->now());
    $r = $t->request('GET', '/v1/health');
    eq(200, $r->status, $r->body);
    eq('ok', NotifyKit::data($r)['status']);
    foreach ([W::SECRET_SAUDI, 'whm_', 'mysql', W::WHATOMATE] as $s) {
        not_contains($s, $r->body);
    }
    eq(404, $t->request('GET', '/v1/nothing')->status);
    eq(405, $t->request('GET', '/v1/devices')->status);
    eq(405, $t->request('PUT', '/v1/devices/install-sara-phone-01', ['Authorization' => 'Bearer access-sara'])->status);
});
