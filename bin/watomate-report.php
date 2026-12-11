<?php

declare(strict_types=1);

/**
 * Watomate Report commands (WhatsApp campaign and customer engagement analytics).
 *
 *   php bin/watomate-report.php sync [--max-seconds=45] [--org=<id>] [--verbose]
 *                                   Read new campaigns, recipients, contacts and messages from Whatomate
 *   php bin/watomate-report.php status   Sync state per organization
 *
 * Hostinger cron (hPanel → Advanced → Cron Jobs, every 5 minutes), separate from the notification cron:
 *   /usr/bin/php /home/<user>/domains/<domain>/inquiry-app/bin/watomate-report.php sync
 *
 * Uses the Whatomate organizations, encrypted API keys and NOTIFY_WHATOMATE_URL of Mobile App
 * Notification. Read-only towards Whatomate; message history is read without marking chats read.
 */
require __DIR__ . '/lib/bootstrap.php';

use App\Notifications\NotificationServices;
use App\Support\Config;
use App\Support\Database;
use App\Support\Logger;
use App\WatomateReport\ReportServices;

$command = $argv[1] ?? 'help';
$opts = cli_options($argv);
if (!in_array($command, ['sync', 'status'], true)) {
    $doc = (string) file_get_contents(__FILE__);
    preg_match('#/\*\*(.*?)\*/#s', $doc, $m);
    echo trim(preg_replace('/^\s*\* ?/m', '', $m[1] ?? '')) . "\n";
    exit($command === 'help' ? 0 : 2);
}

$root = dirname(__DIR__);
$config = Config::fromEnvFile($root);
$db = Database::connect($config->get('db'));
$n = new NotificationServices($config, $db, new Logger($root . '/storage/logs'));
$report = new ReportServices($n);

if (!$n->settings->isConfigured()) {
    fwrite(STDERR, "The Whatomate connection is not configured (NOTIFY_* in .env):\n - " . implode("\n - ", $n->settings->problems) . "\n");
    exit($command === 'sync' ? 0 : 1); // cron: stay quiet so hPanel does not email every run
}
if (!$report->installed()) {
    fwrite(STDERR, "The Watomate Report tables do not exist yet. Run database/migrations/005_watomate_report.sql (or php bin/migrate.php).\n");
    exit($command === 'sync' ? 0 : 1);
}

try {
    if ($command === 'sync') {
        @set_time_limit(0);
        $max = isset($opts['max-seconds']) ? max(5, min(600, (int) $opts['max-seconds'])) : 45;
        $syncer = $report->syncer();
        if (isset($opts['org'])) {
            $org = $n->organizations()->load((int) $opts['org']);
            if ($org === null) {
                fwrite(STDERR, "Unknown organization id.\n");
                exit(1);
            }
            $results = [$org->id => $syncer->syncOrg($org, $max, 'cli')];
        } else {
            $results = $syncer->syncAll($max, 'cron');
        }
        if (!empty($opts['verbose'])) {
            foreach ($results as $id => $r) {
                echo "org {$id}: " . json_encode($r) . "\n";
            }
        }
        $failed = array_filter($results, static fn (array $r): bool => isset($r['ok']) && $r['ok'] === false);
        exit($failed === [] ? 0 : (empty($opts['verbose']) ? 0 : 1));
    }

    // status
    foreach ($db->all('SELECT o.id, o.name, o.api_key_last4, s.* FROM notify_organizations o LEFT JOIN wr_org_state s ON s.org_ref = o.id ORDER BY o.name') as $r) {
        printf("%d %s\n  enabled=%s api_key=%s last_ok=%s last_error=%s\n  campaigns_synced=%s contacts_backfilled=%s last_webhook=%s (%s)\n",
            $r['id'], $r['name'], $r['enabled'] ?? '1', $r['api_key_last4'] ? '****' . $r['api_key_last4'] : 'missing', $r['last_ok_at'] ?? '-',
            $r['last_error'] ?? '-', $r['campaigns_synced_at'] ?? '-', $r['contacts_backfilled'] ?? '0', $r['last_webhook_at'] ?? '-', $r['last_webhook_event'] ?? '-');
        printf("  campaigns=%d recipients=%d contacts=%d messages=%d\n",
            $db->value('SELECT COUNT(*) FROM wr_campaigns WHERE org_ref = ?', [$r['id']]), $db->value('SELECT COUNT(*) FROM wr_recipients WHERE org_ref = ?', [$r['id']]),
            $db->value('SELECT COUNT(*) FROM wr_contacts WHERE org_ref = ?', [$r['id']]), $db->value('SELECT COUNT(*) FROM wr_messages WHERE org_ref = ?', [$r['id']]));
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, $e::class . ': ' . $e->getMessage() . "\n");
    exit(1);
}
