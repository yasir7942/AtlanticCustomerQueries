<?php

declare(strict_types=1);

/**
 * Notification test kit: synthetic Whatomate data (no production data), fake HTTP (Whatomate + Expo),
 * a frozen clock and an in-memory Whatomate directory, wired into the real application and the
 * MySQL test database.
 *
 * Scenario: Sara belongs to UAE (manager) and Saudi (admin), Ali only to UAE (agent), Omar only to
 * Saudi (agent), Mona is a Saudi agent without contacts:read, Khalid is an inactive UAE manager.
 */

use App\Http\Request;
use App\Http\Response;
use App\Notifications\Directory\DirectoryUnavailable;
use App\Notifications\Directory\Member;
use App\Notifications\Directory\OrgAccessSnapshot;
use App\Notifications\Directory\RecipientDirectory;
use App\Notifications\Net\HttpClient;
use App\Notifications\Net\HttpResponse;
use App\Notifications\NotificationServices;
use App\Notifications\Organizations\Organization;
use App\Notifications\Support\Clock;
use App\Notifications\Webhook\SignatureVerifier;
use App\Support\Logger;

final class W
{
    public const ORG_UAE = 'aaaaaaaa-1111-4111-8111-000000000001';
    public const ORG_SAUDI = 'bbbbbbbb-2222-4222-8222-000000000002';

    public const SARA = '5a5a5a5a-0000-4000-8000-000000000001';
    public const ALI = 'a1a1a1a1-0000-4000-8000-000000000002';
    public const OMAR = '0a0a0a0a-0000-4000-8000-000000000003';
    public const MONA = 'b0b0b0b0-0000-4000-8000-000000000004';
    public const KHALID = 'c0c0c0c0-0000-4000-8000-000000000005';

    public const CONTACT_AHMED = 'cccccccc-0000-4000-8000-00000000000a';
    public const CONTACT_FATIMA = 'dddddddd-0000-4000-8000-00000000000b';

    public const ACCOUNT_SAUDI = 'Saudi Main';
    public const ACCOUNT_UAE = 'UAE Main';

    public const WEBHOOK_UAE = 'whk_uae_7Qm2rT9xLp4sV8nB';
    public const WEBHOOK_SAUDI = 'whk_saudi_K3dF6hJ1wZ5cX0yA';
    public const SECRET_UAE = 'uae-secret-0123456789abcdef0123456789abcdef';
    public const SECRET_SAUDI = 'saudi-secret-fedcba9876543210fedcba98765432';

    public const PROJECT_ID = 'f1e2d3c4-b5a6-4978-8a6b-5c4d3e2f1a0b';
    public const WHATOMATE = 'https://whatsapp.example.test';

    public const ROLE_PERMISSIONS = [
        'admin' => ['chat:read', 'chat:write', 'chat.assign:write', 'contacts:read', 'contacts:write', 'organizations:read', 'roles:read', 'webhooks:write'],
        'manager' => ['chat:read', 'chat:write', 'chat.assign:write', 'contacts:read', 'contacts:write', 'organizations:read'],
        'agent' => ['accounts:read', 'chat:read', 'chat:write', 'contacts:read', 'tags:read'],
        'agent_assigned_only' => ['accounts:read', 'chat:read', 'chat:write', 'tags:read'],
    ];

    /** Whatomate sessions (whm_access values) the fake /api/me accepts. */
    public const SESSIONS = [
        'access-sara' => [self::SARA, 'Sara Haddad', 'sara@example.test'],
        'access-ali' => [self::ALI, 'Ali Rahman', 'ali@example.test'],
        'access-omar' => [self::OMAR, 'Omar Saleh', 'omar@example.test'],
        'access-mona' => [self::MONA, 'Mona Aziz', 'mona@example.test'],
    ];

    /** @return array<string, array<string, array{role: string, active: bool}>> */
    public static function memberships(): array
    {
        return [
            self::ORG_UAE => [
                self::SARA => ['role' => 'manager', 'active' => true],
                self::ALI => ['role' => 'agent', 'active' => true],
                self::KHALID => ['role' => 'manager', 'active' => false],
            ],
            self::ORG_SAUDI => [
                self::SARA => ['role' => 'admin', 'active' => true],
                self::OMAR => ['role' => 'agent', 'active' => true],
                self::MONA => ['role' => 'agent_assigned_only', 'active' => true],
            ],
        ];
    }

    /** A message.incoming body shaped exactly like Whatomate's Go json.Marshal output. */
    public static function incomingPayload(
        string $messageId,
        string $contactId = self::CONTACT_AHMED,
        string $account = self::ACCOUNT_SAUDI,
        string $name = 'Ahmed',
        string $phone = '966500000001',
        string $content = 'Is this item available?',
        string $type = 'text',
        array $extra = [],
    ): string {
        $data = ['message_id' => $messageId, 'contact_id' => $contactId, 'contact_phone' => $phone, 'contact_name' => $name, 'message_type' => $type, 'content' => $content]
            + $extra + ['whatsapp_account' => $account, 'direction' => 'incoming'];
        return (string) json_encode(['event' => 'message.incoming', 'timestamp' => '2026-11-25T10:30:00.123456789Z', 'data' => $data], JSON_UNESCAPED_SLASHES);
    }

    public static function messageId(int $n): string
    {
        return sprintf('eeeeeeee-0000-4000-8000-%012d', $n);
    }

    public static function token(string $label): string
    {
        return 'ExponentPushToken[' . str_pad(preg_replace('/[^A-Za-z0-9]/', '', $label) ?? 'x', 22, 'x') . ']';
    }
}

final class FrozenClock implements Clock
{
    public function __construct(private int $now = 1_795_000_000)
    {
    }

    public function now(): int
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }
}

/** Scripted HTTP client: routes requests to handlers and records everything it was asked to send. */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{method: string, pattern: string, handler: callable}> */
    private array $routes = [];
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $requests = [];

    public function on(string $method, string $urlPattern, callable $handler): self
    {
        array_unshift($this->routes, ['method' => $method, 'pattern' => $urlPattern, 'handler' => $handler]);
        return $this;
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutSeconds = 10, bool $verifyTls = true): HttpResponse
    {
        if ($body !== null && ($headers['Content-Encoding'] ?? '') === 'gzip') {
            $body = (string) gzdecode($body);
        }
        $request = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $this->requests[] = $request;
        foreach ($this->routes as $route) {
            if ($route['method'] === $method && preg_match($route['pattern'], $url)) {
                return ($route['handler'])($request);
            }
        }
        throw new LogicException(sprintf('Unexpected HTTP request %s %s', $method, $url));
    }

    public static function json(int $status, array $data, array $headers = []): HttpResponse
    {
        return new HttpResponse($status, $headers, (string) json_encode($data));
    }

    public function requestsTo(string $pattern): array
    {
        return array_values(array_filter($this->requests, static fn (array $r): bool => (bool) preg_match($pattern, $r['url'])));
    }
}

/** In-memory stand-in for Whatomate's membership/role data that tests can change. */
final class FixtureDirectory implements RecipientDirectory
{
    public array $memberships;
    /** @var array<string, list<string>> contact id => assigned user ids */
    public array $owners = [];
    public bool $failing = false;
    /** @var array<string, bool> */
    public array $mask = [];

    public function __construct(private readonly FrozenClock $clock)
    {
        $this->memberships = W::memberships();
    }

    public function snapshot(Organization $org): OrgAccessSnapshot
    {
        if ($this->failing) {
            throw new DirectoryUnavailable('transport', 'Whatomate unreachable (fixture)');
        }
        $members = [];
        foreach ($this->memberships[$org->organizationId] ?? [] as $userId => $m) {
            $members[$userId] = new Member($userId, $m['active'], W::ROLE_PERMISSIONS[$m['role']]);
        }
        return new OrgAccessSnapshot($org->organizationId, $members, $this->mask[$org->organizationId] ?? false, $this->clock->now());
    }

    public function contactOwners(Organization $org, string $contactId): array
    {
        if ($this->failing) {
            throw new DirectoryUnavailable('transport', 'Whatomate unreachable (fixture)');
        }
        return $this->owners[$contactId] ?? [];
    }

    public function removeMember(string $orgId, string $userId): void
    {
        unset($this->memberships[$orgId][$userId]);
    }
}

/** Fully wired notification feature on the MySQL test database with fake Whatomate and Expo. */
final class NotifyKit
{
    public readonly NotificationServices $n;
    public readonly FakeHttpClient $http;
    public readonly FrozenClock $clock;
    public readonly FixtureDirectory $directory;
    public readonly Logger $logger;
    /** @var list<array<string, mixed>> every message handed to Expo */
    public array $pushed = [];
    /** @var callable(array<string, mixed>, int): array<string, mixed> */
    public $ticketFor;
    /** @var array<string, array<string, mixed>> ticket id => receipt */
    public array $receipts = [];
    public int $uaeId = 0;
    public int $saudiId = 0;
    private int $ticketSeq = 0;

    /** @param array<string, string> $notifyEnv NOTIFY_* values without the prefix */
    public function __construct(array $notifyEnv = [], bool $withOrganizations = true)
    {
        notify_reset();
        $env = $notifyEnv + [
            'WHATOMATE_URL' => W::WHATOMATE,
            'ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32)),
            'EXPO_ALLOWED_PROJECT_IDS' => W::PROJECT_ID,
            'RECEIPT_CHECK_DELAY_SECONDS' => '900',
            'TEST_PUSH_ALLOWED_INSTALLATIONS' => 'install-omar-phone-01',
            'DEVICE_REQUESTS_PER_MINUTE' => '100000',
        ];
        $this->http = new FakeHttpClient();
        $this->clock = new FrozenClock();
        $this->directory = new FixtureDirectory($this->clock);
        $clock = $this->clock;
        $this->n = new NotificationServices(
            T::$app->config->with('notify', $env),
            T::db(),
            Logger::memory(),
            $this->http,
            $this->clock,
            null,
            $this->directory,
            null,
            static function (int $seconds) use ($clock): void {
                $clock->advance($seconds); // the cron loop "sleeps" on the frozen clock
            },
        );
        $this->logger = $this->n->logger; // the services keep their own (info-level) copy
        T::$app->setNotifications($this->n);

        // Fake Whatomate GET /api/me: the session value arrives as the whm_access cookie.
        $this->http->on('GET', '#^' . preg_quote(W::WHATOMATE, '#') . '/api/me$#', static function (array $req): HttpResponse {
            $cookie = $req['headers']['Cookie'] ?? '';
            $access = str_starts_with($cookie, 'whm_access=') ? substr($cookie, 11) : '';
            if (!isset(W::SESSIONS[$access])) {
                return FakeHttpClient::json(401, ['status' => 'error', 'message' => 'Invalid or expired token']);
            }
            [$id, $name, $email] = W::SESSIONS[$access];
            return FakeHttpClient::json(200, ['status' => 'success', 'data' => ['id' => $id, 'full_name' => $name, 'email' => $email, 'organization_id' => W::ORG_UAE, 'is_active' => true]]);
        });
        $this->ticketFor = fn (array $message, int $i): array => ['status' => 'ok', 'id' => 'ticket-' . (++$this->ticketSeq)];
        $this->http->on('POST', '#/push/send$#', function (array $req): HttpResponse {
            $tickets = [];
            foreach (json_decode((string) $req['body'], true) as $i => $message) {
                $this->pushed[] = $message;
                $tickets[] = ($this->ticketFor)($message, $i);
            }
            return FakeHttpClient::json(200, ['data' => $tickets]);
        });
        $this->http->on('POST', '#/push/getReceipts$#', function (array $req): HttpResponse {
            $data = [];
            foreach (json_decode((string) $req['body'], true)['ids'] as $id) {
                if (isset($this->receipts[$id])) {
                    $data[$id] = $this->receipts[$id];
                }
            }
            return FakeHttpClient::json(200, ['data' => $data]);
        });

        if ($withOrganizations) {
            $repo = $this->n->organizations();
            $base = ['api_key' => 'whm_' . str_repeat('a1', 16), 'preview' => 'allow', 'mask_phone_numbers' => 'auto', 'whatsapp_accounts' => []];
            $this->uaeId = $repo->create(['name' => 'UAE Sales', 'whatomate_org_id' => W::ORG_UAE] + $base, null, W::WEBHOOK_UAE, W::SECRET_UAE)['id'];
            $this->saudiId = $repo->create(['name' => 'Saudi Sales', 'whatomate_org_id' => W::ORG_SAUDI] + $base, null, W::WEBHOOK_SAUDI, W::SECRET_SAUDI)['id'];
        }
    }

    /** Send a request through the real application (routing, headers, error handling). */
    public function request(string $method, string $path, array $headers = [], string $body = '', bool $runAfter = false): Response
    {
        $headers += $body !== '' ? ['Content-Type' => 'application/json', 'Content-Length' => (string) strlen($body)] : [];
        $query = [];
        if (str_contains($path, '?')) {
            [$path, $qs] = explode('?', $path, 2);
            parse_str($qs, $query);
        }
        $res = T::$app->handle(new Request($method, '/api/notifications' . $path, $query, [], $headers, $body, ['REMOTE_ADDR' => '203.0.113.9', 'HTTPS' => 'on']));
        if ($runAfter && $res->after !== null) {
            ($res->after)();
        }
        return $res;
    }

    public static function data(Response $r): array
    {
        return (array) json_decode($r->body, true);
    }

    public function webhook(string $webhookId, string $rawBody, ?string $signature, bool $runAfter = false): Response
    {
        $headers = ['User-Agent' => 'Whatomate-Webhook/1.0'];
        if ($signature !== null) {
            $headers['X-Webhook-Signature'] = $signature;
        }
        return $this->request('POST', '/v1/webhooks/whatomate/' . $webhookId, $headers, $rawBody, $runAfter);
    }

    public function sendSaudiMessage(string $messageId, array $overrides = [], bool $runAfter = false): Response
    {
        $body = W::incomingPayload($messageId, ...$overrides);
        return $this->webhook(W::WEBHOOK_SAUDI, $body, SignatureVerifier::sign($body, W::SECRET_SAUDI), $runAfter);
    }

    public function sendUaeMessage(string $messageId): Response
    {
        $body = W::incomingPayload($messageId, W::CONTACT_FATIMA, W::ACCOUNT_UAE, 'Fatima', '971500000002', 'Hello UAE');
        return $this->webhook(W::WEBHOOK_UAE, $body, SignatureVerifier::sign($body, W::SECRET_UAE));
    }

    public function register(string $access, string $installationId, string $token, array $extra = []): Response
    {
        $body = (string) json_encode($extra + [
            'installation_id' => $installationId, 'expo_push_token' => $token, 'platform' => 'android',
            'expo_project_id' => W::PROJECT_ID, 'app_environment' => 'development', 'app_version' => '1.0.0', 'preview_enabled' => true,
        ]);
        return $this->request('POST', '/v1/devices', ['Authorization' => 'Bearer ' . $access], $body);
    }

    /** Sara has a phone and a tablet. */
    public function registerStandardDevices(): void
    {
        $this->register('access-sara', 'install-sara-phone-01', W::token('saraphone'));
        $this->register('access-sara', 'install-sara-tablet-1', W::token('saratablet'));
        $this->register('access-ali', 'install-ali-phone-001', W::token('aliphone'));
        $this->register('access-omar', 'install-omar-phone-01', W::token('omarphone'));
        $this->register('access-mona', 'install-mona-phone-01', W::token('monaphone'));
    }

    /** @return array{events: int, deliveries: int, receipts: int} */
    public function work(): array
    {
        return $this->n->runner()->runOnce();
    }

    public function forgetDirectoryCache(): void
    {
        $this->n->directory()->forget();
    }

    /** @return list<string> */
    public function pushedTokens(): array
    {
        $tokens = array_map(static fn (array $m): string => (string) $m['to'], $this->pushed);
        sort($tokens);
        return $tokens;
    }

    public function deliveryFor(string $installationId): ?array
    {
        return T::db()->one(
            'SELECT d.* FROM notify_deliveries d JOIN notify_devices v ON v.id = d.device_id WHERE v.installation_id = ? ORDER BY d.id DESC LIMIT 1',
            [$installationId]
        );
    }
}

/** Empty every notification table (the inquiry tables are left alone). */
function notify_reset(): void
{
    $pdo = T::db()->pdo();
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['notify_deliveries', 'notify_events', 'notify_devices', 'notify_organizations', 'notify_provider_issues', 'notify_directory_cache', 'notify_runtime', 'notify_mobile_reads', 'wr_messages', 'wr_recipients', 'wr_campaigns', 'wr_contacts', 'wr_sync_log', 'wr_org_state'] as $t) {
        $pdo->exec("TRUNCATE TABLE {$t}");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    T::$app->setNotifications(null);
}

function contains_value(mixed $needle, array $haystack, string $message = ''): void
{
    ok(in_array($needle, $haystack, true), ($message !== '' ? $message . ': ' : '') . 'expected list to contain ' . var_export($needle, true));
}

function not_contains_value(mixed $needle, array $haystack, string $message = ''): void
{
    ok(!in_array($needle, $haystack, true), ($message !== '' ? $message . ': ' : '') . 'expected list not to contain ' . var_export($needle, true));
}
