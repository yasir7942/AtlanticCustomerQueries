<?php

declare(strict_types=1);

require_once __DIR__ . '/notify_kit.php';

$G = 'Notifications 5 / Admin pages: Mobile App Notification menu with the existing sign-in and roles';

/** @return array{0: Client, 1: Client, 2: Client} developer, director, user */
function notify_admin_clients(): array
{
    T::db()->run('UPDATE users SET password_hash = ? WHERE role = "developer"', [App\Auth\Passwords::hash('developer passphrase')]);
    $dev = T::db()->one('SELECT * FROM users WHERE role = "developer" AND status = "active" ORDER BY id LIMIT 1') ?? make_user('developer', 'notify-dev@example.test', 'developer passphrase');
    if (T::db()->one('SELECT id FROM users WHERE email = ?', ['notify-dir@example.test']) === null) {
        make_user('director', 'notify-dir@example.test');
        make_user('user', 'notify-user@example.test');
    }
    $d = new Client();
    eq(303, $d->login($dev['email'], 'developer passphrase')->status, 'developer login');
    $r = new Client();
    eq(303, $r->login('notify-dir@example.test', 'correct horse battery')->status, 'director login');
    $u = new Client();
    eq(303, $u->login('notify-user@example.test', 'correct horse battery')->status, 'user login');
    return [$d, $r, $u];
}

test($G, 'Developers and Directors see the Mobile App Notification menu and every page; Users do not', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    $t->sendSaudiMessage(W::messageId(1));
    $t->work();
    $eventId = (int) T::db()->value('SELECT id FROM notify_events');
    [$dev, $dir, $user] = notify_admin_clients();
    $pages = ['/notifications', '/notifications/setup', '/notifications/organizations', '/notifications/organizations/' . $t->saudiId,
        '/notifications/devices', '/notifications/devices?filter=all&q=sara', '/notifications/deliveries', '/notifications/deliveries?org=' . $t->saudiId . '&state=fanned_out',
        '/notifications/deliveries/' . $eventId, '/notifications/issues'];
    foreach (['developer' => $dev, 'director' => $dir] as $role => $c) {
        contains('>Mobile App Notification</a>', $c->get('/')->body, "{$role} sees the menu");
        foreach ($pages as $p) {
            [$path, $qs] = array_pad(explode('?', $p, 2), 2, '');
            parse_str($qs, $q);
            $r = $c->get($path, $q);
            eq(200, $r->status, "{$role} GET {$p}");
            contains('</html>', $r->body, "{$role} GET {$p} complete");
            contains('class="subnav"', $r->body, "{$p} has the Notifications sub-menu");
        }
    }
    eq(200, $dev->get('/notifications/organizations/new')->status);
    eq(403, $dir->get('/notifications/organizations/new')->status, 'Directors cannot add organizations');
    not_contains('>Mobile App Notification</a>', $user->get('/')->body, 'Users do not see the menu');
    eq(403, $user->get('/notifications')->status);
    eq(303, (new Client())->get('/notifications')->status, 'guests are sent to sign in');

    $phones = $dev->get('/notifications/devices')->body;
    contains('Sara Haddad', $phones);
    not_contains('ExponentPushToken', $phones, 'push tokens are never shown');
    $event = $dev->get('/notifications/deliveries/' . $eventId)->body;
    not_contains('Is this item available?', $event, 'message text is never shown');
});

test($G, 'a Developer adds an organization: the secret is shown once, stored encrypted, and the webhook works', function () {
    $t = new NotifyKit([], false);
    [$dev, $dir] = notify_admin_clients();
    $bad = $dev->post('/notifications/organizations', ['name' => '', 'whatomate_org_id' => 'nope', 'api_key' => 'abc', 'preview' => 'allow', 'mask_phone_numbers' => 'auto']);
    eq(422, $bad->status);
    contains('Paste the organization ID', $bad->body);

    $key = 'whm_' . str_repeat('Z9', 16);
    $r = $dev->post('/notifications/organizations', ['name' => 'Qatar Sales', 'whatomate_org_id' => 'eeeeeeee-3333-4333-8333-000000000003', 'api_key' => $key, 'preview' => 'allow', 'mask_phone_numbers' => 'yes', 'whatsapp_accounts' => "Qatar Main\nQatar Support"]);
    eq(303, $r->status);
    $id = (int) T::db()->value("SELECT id FROM notify_organizations WHERE name = 'Qatar Sales'");
    $page = $dev->get('/notifications/organizations/' . $id)->body;
    preg_match('/id="webhook-secret"[^>]*value="([0-9a-f]{64})"|value="([0-9a-f]{64})"[^>]*id="webhook-secret"/', $page, $m);
    $secret = $m[1] ?: ($m[2] ?? '');
    eq(64, strlen($secret), 'secret shown after creation');
    contains('/api/notifications/v1/webhooks/whatomate/whk_', $page, 'webhook URL shown');
    not_contains($secret, $dev->get('/notifications/organizations/' . $id)->body, 'secret shown only once');
    $row = T::db()->one('SELECT * FROM notify_organizations WHERE id = ?', [$id]);
    not_contains($secret, (string) json_encode($row), 'secret encrypted at rest');
    not_contains($key, (string) json_encode($row), 'API key encrypted at rest');
    eq(substr($key, -4), $row['api_key_last4']);
    not_contains($key, $dev->get('/notifications/organizations/' . $id)->body, 'API key never shown');
    eq(['Qatar Main', 'Qatar Support'], json_decode((string) $row['whatsapp_accounts'], true));

    $body = W::incomingPayload(W::messageId(5), account: 'Qatar Main');
    $res = $t->webhook((string) $row['webhook_id'], $body, App\Notifications\Webhook\SignatureVerifier::sign($body, $secret));
    eq(202, $res->status, $res->body);
    eq('notify.organization.create', T::db()->value("SELECT action FROM audit_log WHERE action LIKE 'notify.%' ORDER BY id DESC LIMIT 1"));
    not_contains($key, (string) json_encode(T::db()->all('SELECT * FROM audit_log')), 'audit log has no API key');

    $dup = $dev->post('/notifications/organizations', ['name' => 'Again', 'whatomate_org_id' => 'eeeeeeee-3333-4333-8333-000000000003', 'preview' => 'allow', 'mask_phone_numbers' => 'auto']);
    eq(422, $dup->status, 'the same Whatomate organization cannot be added twice');
    eq(403, $dir->post('/notifications/organizations/' . $id . '/rotate-secret')->status, 'Directors cannot rotate secrets');
});

test($G, 'rotating the secret keeps the old one for 24 hours unless stopped immediately', function () {
    $t = new NotifyKit();
    [$dev] = notify_admin_clients();
    $body = W::incomingPayload(W::messageId(11));
    eq(303, $dev->post('/notifications/organizations/' . $t->saudiId . '/rotate-secret')->status);
    $t->n->organizations()->forget();
    eq(202, $t->webhook(W::WEBHOOK_SAUDI, $body, App\Notifications\Webhook\SignatureVerifier::sign($body, W::SECRET_SAUDI))->status, 'old secret still accepted');
    eq(303, $dev->post('/notifications/organizations/' . $t->saudiId . '/rotate-secret', ['immediate' => '1'])->status);
    $t->n->organizations()->forget();
    $body2 = W::incomingPayload(W::messageId(12));
    eq(401, $t->webhook(W::WEBHOOK_SAUDI, $body2, App\Notifications\Webhook\SignatureVerifier::sign($body2, W::SECRET_SAUDI))->status, 'old secret rejected after immediate rotation');
});

test($G, 'API key replacement, connection check, deactivation and settings are Developer actions and audited', function () {
    $t = new NotifyKit();
    [$dev, $dir] = notify_admin_clients();
    $t->http->on('GET', '#/api/roles\?#', static fn () => FakeHttpClient::json(200, ['status' => 'success', 'data' => ['roles' => [['id' => 'f0000000-0000-4000-8000-0000000000a1', 'permissions' => W::ROLE_PERMISSIONS['admin']]], 'total' => 1]]));
    $t->http->on('GET', '#/api/organizations/members\?#', static fn () => FakeHttpClient::json(200, ['status' => 'success', 'data' => ['members' => [['user_id' => W::SARA, 'role_id' => 'f0000000-0000-4000-8000-0000000000a1', 'is_active' => true]], 'total' => 1]]));
    $t->http->on('GET', '#/api/org/settings$#', static fn () => FakeHttpClient::json(200, ['status' => 'success', 'data' => ['mask_phone_numbers' => false]]));

    eq(303, $dev->post('/notifications/organizations/' . $t->saudiId . '/api-key', ['api_key' => 'not-a-key'])->status);
    eq('a1a1', T::db()->value('SELECT api_key_last4 FROM notify_organizations WHERE id = ?', [$t->saudiId]), 'invalid key ignored');
    eq(303, $dev->post('/notifications/organizations/' . $t->saudiId . '/api-key', ['api_key' => 'whm_' . str_repeat('c3', 16)])->status);
    eq('c3c3', T::db()->value('SELECT api_key_last4 FROM notify_organizations WHERE id = ?', [$t->saudiId]));

    eq(303, $dev->post('/notifications/organizations/' . $t->saudiId . '/check')->status);
    contains('Connected to Whatomate: 1 member', $dev->get('/notifications/organizations/' . $t->saudiId)->body);
    $check = $t->http->requestsTo('#/api/organizations/members#')[0];
    eq('whm_' . str_repeat('c3', 16), $check['headers']['X-API-Key'], 'the new key is used, only towards Whatomate');

    eq(303, $dev->post('/notifications/organizations/' . $t->saudiId, ['name' => 'KSA Sales', 'preview' => 'never', 'mask_phone_numbers' => 'no', 'whatsapp_accounts' => ''])->status);
    eq('KSA Sales', T::db()->value('SELECT name FROM notify_organizations WHERE id = ?', [$t->saudiId]));
    eq(303, $dev->post('/notifications/organizations/' . $t->saudiId . '/status', ['status' => 'inactive'])->status);
    eq('inactive', T::db()->value('SELECT status FROM notify_organizations WHERE id = ?', [$t->saudiId]));
    eq(403, $dir->post('/notifications/organizations/' . $t->saudiId . '/status', ['status' => 'active'])->status);

    $actions = array_column(T::db()->all("SELECT action FROM audit_log WHERE action LIKE 'notify.organization.%' ORDER BY id"), 'action');
    foreach (['notify.organization.api_key', 'notify.organization.update', 'notify.organization.deactivate'] as $a) {
        contains_value($a, $actions, $a);
    }
});

test($G, 'a Developer stops alerts to a phone and sends test alerts only to allow-listed phones', function () {
    $t = new NotifyKit();
    $t->registerStandardDevices();
    [$dev, $dir] = notify_admin_clients();
    $omar = (int) T::db()->value("SELECT id FROM notify_devices WHERE installation_id = 'install-omar-phone-01'");
    $ali = (int) T::db()->value("SELECT id FROM notify_devices WHERE installation_id = 'install-ali-phone-001'");
    contains('Send test alert', $dev->get('/notifications/devices')->body);
    eq(303, $dev->post('/notifications/devices/' . $omar . '/test')->status);
    eq(1, count($t->pushed));
    eq('test', $t->pushed[0]['data']['type']);
    eq(W::token('omarphone'), $t->pushed[0]['to']);
    eq(303, $dev->post('/notifications/devices/' . $ali . '/test')->status);
    eq(1, count($t->pushed), 'not allow-listed: refused');
    eq(403, $dir->post('/notifications/devices/' . $ali . '/deactivate')->status, 'Directors cannot stop alerts');
    eq(303, $dev->post('/notifications/devices/' . $ali . '/deactivate')->status);
    $row = T::db()->one('SELECT active, deactivated_reason FROM notify_devices WHERE id = ?', [$ali]);
    eq([0, 'admin'], [(int) $row['active'], $row['deactivated_reason']]);
});

test($G, 'credential issues are listed and a Developer marks them fixed', function () {
    $t = new NotifyKit();
    $t->n->providerIssues()->record('InvalidCredentials', W::PROJECT_ID, 'FCM key invalid', $t->clock->now());
    [$dev, $dir] = notify_admin_clients();
    contains('Push credentials need attention', $dev->get('/notifications')->body);
    contains('InvalidCredentials', $dir->get('/notifications/issues')->body);
    eq(403, $dir->post('/notifications/issues/resolve', ['code' => 'InvalidCredentials', 'scope' => W::PROJECT_ID])->status);
    eq(303, $dev->post('/notifications/issues/resolve', ['code' => 'InvalidCredentials', 'scope' => W::PROJECT_ID])->status);
    eq([], $t->n->providerIssues()->open());
});

test($G, 'when notifications are not configured the pages say what is missing and the inquiry pages still work', function () {
    notify_reset();
    [$dev] = notify_admin_clients();
    $page = $dev->get('/notifications/setup')->body;
    contains('NOTIFY_WHATOMATE_URL', $page);
    contains('not fully configured', $page);
    eq(200, $dev->get('/notifications')->status);
    eq(200, $dev->get('/inbox')->status);
    eq(200, $dev->get('/')->status);
});
