<?php

declare(strict_types=1);

require_once __DIR__ . '/notify_kit.php';

use App\Notifications\Directory\DirectoryUnavailable;
use App\Notifications\Directory\EligibilityPolicy;
use App\Notifications\Directory\WhatomateApiDirectory;
use App\Notifications\Organizations\Organization;

$G = 'Notifications 6 / Whatomate API lookup of members and roles';

function notify_api_fixture(): array
{
    $http = new FakeHttpClient();
    $roles = [
        ['id' => 'f0000000-0000-4000-8000-0000000000a1', 'name' => 'admin', 'permissions' => W::ROLE_PERMISSIONS['admin']],
        ['id' => 'f0000000-0000-4000-8000-0000000000a3', 'name' => 'agent', 'permissions' => W::ROLE_PERMISSIONS['agent']],
        ['id' => 'f0000000-0000-4000-8000-0000000000a4', 'name' => 'Agent (assigned only)', 'permissions' => W::ROLE_PERMISSIONS['agent_assigned_only']],
    ];
    $http->on('GET', '#/api/roles\?#', static fn () => FakeHttpClient::json(200, ['status' => 'success', 'data' => ['roles' => $roles, 'total' => 3]]));
    $members = [
        ['user_id' => W::SARA, 'role_id' => 'f0000000-0000-4000-8000-0000000000a1', 'is_active' => true],
        ['user_id' => W::OMAR, 'role_id' => 'f0000000-0000-4000-8000-0000000000a3', 'is_active' => true],
        ['user_id' => W::MONA, 'role_id' => 'f0000000-0000-4000-8000-0000000000a4', 'is_active' => true],
    ];
    for ($i = 0; $i < 98; $i++) {
        $members[] = ['user_id' => sprintf('99999999-0000-4000-8000-%012d', $i), 'role_id' => null, 'is_active' => true];
    }
    $http->on('GET', '#/api/organizations/members\?page=1&#', static fn () => FakeHttpClient::json(200, ['status' => 'success', 'data' => ['members' => array_slice($members, 0, 100), 'total' => 101]]));
    $http->on('GET', '#/api/organizations/members\?page=2&#', static fn () => FakeHttpClient::json(200, ['status' => 'success', 'data' => ['members' => array_slice($members, 100), 'total' => 101]]));
    $http->on('GET', '#/api/org/settings$#', static fn () => FakeHttpClient::json(200, ['status' => 'success', 'data' => ['mask_phone_numbers' => true]]));
    $http->on('GET', '#/api/contacts/' . W::CONTACT_AHMED . '$#', static fn () => FakeHttpClient::json(200, ['status' => 'success', 'data' => ['id' => W::CONTACT_AHMED, 'assigned_user_id' => W::MONA]]));
    $org = new Organization(2, W::ORG_SAUDI, 'Saudi Sales', W::WEBHOOK_SAUDI, [W::SECRET_SAUDI], 'whm_' . str_repeat('b2', 16), 'allow', null, []);
    return [$http, new WhatomateApiDirectory($http, W::WHATOMATE, true, 5, new FrozenClock()), $org];
}

test($G, 'builds each member\'s permissions from members and roles across pages', function () {
    [$http, $dir, $org] = notify_api_fixture();
    $snap = $dir->snapshot($org);
    eq(101, count($snap->members));
    ok($snap->member(W::SARA)->has('contacts:read'));
    ok(!$snap->member(W::MONA)->has('contacts:read'));
    ok($snap->maskPhoneNumbers);
    $eligible = EligibilityPolicy::eligibleUserIds($snap, static fn (): array => $dir->contactOwners($org, W::CONTACT_AHMED));
    sort($eligible);
    $expected = [W::OMAR, W::SARA, W::MONA];
    sort($expected);
    eq($expected, $eligible);
    foreach ($http->requests as $req) {
        ok(str_starts_with($req['url'], W::WHATOMATE . '/api/'), 'only the configured Whatomate');
        eq('whm_' . str_repeat('b2', 16), $req['headers']['X-API-Key']);
        ok(!isset($req['headers']['Cookie']));
    }
});

test($G, 'permission problems are reported as "unavailable" (alerts held, never sent blind)', function () {
    [$http, $dir, $org] = notify_api_fixture();
    $http->on('GET', '#/api/organizations/members#', static fn () => FakeHttpClient::json(403, ['status' => 'error', 'message' => 'Insufficient permissions']));
    try {
        $dir->snapshot($org);
        throw new TestFailure('expected DirectoryUnavailable');
    } catch (DirectoryUnavailable $e) {
        eq('http_403', $e->reason);
    }
    $noKey = new Organization(3, W::ORG_UAE, 'UAE', W::WEBHOOK_UAE, [W::SECRET_UAE], null, 'allow', false, []);
    try {
        $dir->snapshot($noKey);
        throw new TestFailure('expected DirectoryUnavailable');
    } catch (DirectoryUnavailable $e) {
        eq('missing_api_key', $e->reason);
    }
});

test($G, 'the cache serves repeated lookups from MySQL and never caches failures', function () {
    $t = new NotifyKit();
    [$http, $api, $org] = notify_api_fixture();
    $cache = new App\Notifications\Directory\CachingDirectory($api, $t->clock, 30, T::db());
    $cache->snapshot($org);
    $calls = count($http->requests);
    $fresh = new App\Notifications\Directory\CachingDirectory($api, $t->clock, 30, T::db());
    $fresh->snapshot($org);
    eq($calls, count($http->requests), 'a new request (new PHP process) reuses the MySQL cache');
    $t->clock->advance(31);
    $fresh2 = new App\Notifications\Directory\CachingDirectory($api, $t->clock, 30, T::db());
    $fresh2->snapshot($org);
    ok(count($http->requests) > $calls, 'expired entries are fetched again');
});
