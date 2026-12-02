<?php

declare(strict_types=1);

/**
 * Mobile notification commands (Atlantic Chat alerts).
 *
 *   php bin/notifications.php cron [--max-seconds=50]   Run from cron every minute: retries, receipts, clean-up
 *   php bin/notifications.php run-once                  Process whatever is due once and exit
 *   php bin/notifications.php status                    Queue, phones, credentials and webhook status
 *   php bin/notifications.php config:check              Validate NOTIFY_* settings and reach Whatomate/Expo
 *   php bin/notifications.php key:generate              Print a new NOTIFY_ENCRYPTION_KEY value
 *   php bin/notifications.php test-push <installation>  Send a test alert to a phone in NOTIFY_TEST_PUSH_ALLOWED_INSTALLATIONS
 *   php bin/notifications.php webhook:sign <org-id> <file>  Print the X-Webhook-Signature for a local test payload
 *   php bin/notifications.php prune                     Erase old previews and queue rows now
 *   php bin/notifications.php organizations:import <organizations.json>
 *                                                       Import organizations from the former notification-service-php
 *                                                       (keeps each webhook id and secret, so Whatomate keeps working
 *                                                       once its webhook URL host is changed)
 *
 * Hostinger cron (hPanel → Advanced → Cron Jobs, every minute):
 *   /usr/bin/php /home/<user>/domains/<domain>/inquiry-app/bin/notifications.php cron
 */
require __DIR__ . '/lib/bootstrap.php';

use App\Notifications\NotificationServices;
use App\Notifications\Push\ExpoResult;
use App\Notifications\Support\SecretBox;
use App\Notifications\Webhook\SignatureVerifier;
use App\Support\Config;
use App\Support\Database;
use App\Support\Logger;

$command = $argv[1] ?? 'help';
$opts = cli_options($argv);
$args = array_values(array_filter(array_slice($argv, 2), static fn (string $a): bool => !str_starts_with($a, '--')));

if ($command === 'key:generate') {
    echo 'NOTIFY_ENCRYPTION_KEY=' . SecretBox::generateKey() . "\n";
    echo "Put this line in .env (outside public_html) and keep a copy somewhere safe: without it the saved\n";
    echo "webhook secrets and Whatomate API keys cannot be read (you would have to enter them again).\n";
    exit(0);
}
if (!in_array($command, ['cron', 'run-once', 'status', 'config:check', 'test-push', 'webhook:sign', 'prune', 'organizations:import'], true)) {
    $doc = (string) file_get_contents(__FILE__);
    preg_match('#/\*\*(.*?)\*/#s', $doc, $m);
    echo trim(preg_replace('/^\s*\* ?/m', '', $m[1] ?? '')) . "\n";
    exit($command === 'help' ? 0 : 2);
}

$root = dirname(__DIR__);
$config = Config::fromEnvFile($root);
$db = Database::connect($config->get('db'));
$n = new NotificationServices($config, $db, new Logger($root . '/storage/logs'));
$s = $n->settings;

if ($command !== 'config:check' && !$s->isConfigured()) {
    fwrite(STDERR, "Notifications are not configured:\n - " . implode("\n - ", $s->problems) . "\nSee .env.example (NOTIFY_*).\n");
    exit($command === 'cron' ? 0 : 1); // cron: stay quiet-success so hPanel does not email every minute
}

try {
    switch ($command) {
        case 'cron':
            $result = $n->runner()->runFor(isset($opts['max-seconds']) ? max(5, (int) $opts['max-seconds']) : null);
            if (!empty($opts['verbose'])) {
                echo $result['locked'] ? "Another cron run is still working; skipped.\n" : sprintf("events=%d deliveries=%d receipts=%d%s\n", $result['events'], $result['deliveries'], $result['receipts'], $result['pruned'] ? ' pruned=' . json_encode($result['pruned']) : '');
            }
            exit(0);

        case 'run-once':
            $r = $n->runner()->runOnce();
            printf("events=%d deliveries=%d receipts=%d\n", $r['events'], $r['deliveries'], $r['receipts']);
            exit(0);

        case 'prune':
            echo json_encode((new App\Notifications\Worker\Pruner($db, $s, $n->clock()))->prune()) . "\n";
            exit(0);

        case 'status':
            $now = $n->clock()->now();
            echo "Organizations:\n";
            foreach ($n->organizations()->listRows() as $o) {
                printf("  #%d %-28s %-8s api_key=%s last_message=%s\n", $o['id'], $o['name'], $o['status'], $o['has_api_key'] ? '…' . $o['api_key_last4'] : 'MISSING', $o['last_event_at'] ? gmdate('Y-m-d H:i', (int) $o['last_event_at']) . 'Z' : 'never');
            }
            $c = $n->devices()->counts();
            printf("Phones: %d active (%d staff), %d inactive\n", $c['active'], $c['users'], $c['inactive']);
            echo "Events by state: " . json_encode($n->events()->countsByState()) . "\n";
            echo "Deliveries by state: " . json_encode($n->deliveries()->countsByState()) . "\n";
            echo "Errors (24h): " . json_encode($n->deliveries()->recentErrors($now, 86400)) . "\n";
            $cron = $n->runtime()->get(App\Notifications\Worker\Runner::LAST_CRON);
            echo 'Cron last run: ' . ($cron === null ? 'never' : ($now - $cron['updated_at']) . ' s ago') . "\n";
            foreach ($n->providerIssues()->open() as $i) {
                echo "OPEN ISSUE: {$i['code']} ({$i['scope']}) x{$i['occurrences']}\n";
            }
            exit(0);

        case 'config:check':
            $ok = true;
            foreach ($s->problems as $p) {
                echo "FAIL  $p\n";
                $ok = false;
            }
            $tables = (int) $db->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'notify\\_%'");
            echo ($tables >= 7 ? 'OK    ' : 'FAIL  ') . "notify_* tables: $tables of 7 (run php bin/migrate.php)\n";
            $ok = $ok && $tables >= 7;
            if ($s->whatomateUrl !== '' && empty($opts['skip-network'])) {
                try {
                    $r = $n->http()->request('GET', $s->whatomateUrl . '/api/me', ['Accept' => 'application/json'], null, $s->whatomateTimeoutSeconds, $s->whatomateTlsVerify);
                    echo ($r->status === 401 ? 'OK    ' : 'WARN  ') . "Whatomate reachable at {$s->whatomateUrl} (GET /api/me without a session returned {$r->status}; 401 expected)\n";
                } catch (Throwable $e) {
                    echo "FAIL  Whatomate not reachable at {$s->whatomateUrl}: {$e->getMessage()}\n";
                    $ok = false;
                }
                foreach ($s->problems === [] ? $n->organizations()->active() : [] as $org) {
                    try {
                        $r = $n->apiDirectory()->check($org);
                        echo "OK    {$org->displayName}: API key works ({$r['members']} members)\n";
                    } catch (Throwable $e) {
                        echo "FAIL  {$org->displayName}: {$e->getMessage()}\n";
                        $ok = false;
                    }
                }
            }
            exit($ok ? 0 : 1);

        case 'test-push':
            $inst = strtolower($args[0] ?? '');
            if (!in_array($inst, $s->testPushInstallations, true)) {
                fwrite(STDERR, "Refused: $inst is not listed in NOTIFY_TEST_PUSH_ALLOWED_INSTALLATIONS.\n");
                exit(1);
            }
            $device = $n->devices()->findByInstallation($inst);
            if ($device === null || (int) $device['active'] !== 1) {
                fwrite(STDERR, "No active registration for $inst. Open Atlantic Chat on that phone while signed in.\n");
                exit(1);
            }
            $result = $n->expo()->send([[
                'to' => (string) $device['expo_push_token'],
                'title' => (string) ($opts['title'] ?? 'Atlantic Chat test'),
                'body' => (string) ($opts['body'] ?? 'Test alert from the server. Notifications work on this phone.'),
                'data' => ['type' => 'test', 'v' => 1],
                'sound' => 'default', 'priority' => 'high', 'channelId' => $s->androidChannelId, 'ttl' => 600,
            ]]);
            if ($result->kind !== ExpoResult::OK) {
                echo "Expo request {$result->kind}: {$result->errorCode} {$result->errorMessage}\n";
                exit(1);
            }
            echo 'Ticket: ' . json_encode($result->items[0] ?? null) . "\n";
            exit(0);

        case 'organizations:import':
            $file = (string) ($args[0] ?? '');
            $json = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!is_array($json) || !is_array($json['organizations'] ?? null)) {
                fwrite(STDERR, "Usage: php bin/notifications.php organizations:import <organizations.json> (the former service's file)\n");
                exit(2);
            }
            $imported = 0;
            foreach ($json['organizations'] as $i => $row) {
                $row = is_array($row) ? $row : [];
                [$data, $errors] = App\Notifications\Organizations\OrganizationRepository::validate([
                    'name' => (string) ($row['display_name'] ?? $row['key'] ?? ''),
                    'whatomate_org_id' => (string) ($row['organization_id'] ?? ''),
                    'api_key' => (string) ($row['whatomate_api_key'] ?? ''),
                    'preview' => (string) ($row['preview'] ?? 'allow'),
                    'mask_phone_numbers' => match ($row['mask_phone_numbers'] ?? 'auto') { true => 'yes', false => 'no', default => 'auto' },
                    'whatsapp_accounts' => implode("\n", array_filter((array) ($row['whatsapp_accounts'] ?? []), 'is_string')),
                ], true);
                if ($errors) {
                    echo "SKIP  organizations[$i]: " . implode(' ', $errors) . "\n";
                    continue;
                }
                try {
                    $created = $n->organizations()->create($data, null, (string) ($row['webhook_id'] ?? ''), (string) ($row['webhook_secret'] ?? ''));
                    echo "OK    {$data['name']} imported as #{$created['id']}. Webhook URL: " . $n->webhookUrl((string) $row['webhook_id']) . "\n";
                    $imported++;
                } catch (DomainException $e) {
                    echo "SKIP  {$data['name']}: {$e->getMessage()}\n";
                }
            }
            echo "$imported organization(s) imported. In Whatomate, change each webhook URL to the one printed above; the secret stays the same.\n";
            exit(0);

        case 'webhook:sign':
            $org = $n->organizations()->byKey((string) ($args[0] ?? ''));
            $file = (string) ($args[1] ?? '');
            if ($org === null || !is_file($file)) {
                fwrite(STDERR, "Usage: php bin/notifications.php webhook:sign <organization id> <payload.json>\n");
                exit(2);
            }
            echo SignatureVerifier::sign((string) file_get_contents($file), $org->webhookSecrets[0]) . "\n";
            exit(0);
    }
} catch (Throwable $e) {
    $n->logger->error('Notification command failed', ['command' => $command, 'type' => $e::class, 'detail' => $e->getMessage()]);
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
