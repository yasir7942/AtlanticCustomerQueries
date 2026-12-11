<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\NotFound;
use App\Http\Response;
use App\Notifications\Directory\DirectoryUnavailable;
use App\Notifications\Organizations\OrganizationRepository;
use App\Notifications\Push\ExpoPushClient;
use App\Notifications\Push\ExpoResult;
use App\Notifications\Queue\DeliveryRepository;
use App\Notifications\Queue\EventRepository;
use App\Notifications\Worker\Runner;
use App\Support\Time;

/**
 * Notifications menu: Whatomate organizations, registered phones, alert deliveries and push
 * credential issues for the Atlantic Chat mobile app. Directors can view; Developers manage.
 * Uses this application's own sign-in and roles; phones never sign in here.
 */
final class NotificationController
{
    private const PER_PAGE = 50;

    public function overview(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $now = $n->clock()->now();
        $orgs = $n->db->all('SELECT id, name, status, api_key_last4, last_test_at, last_event_at, last_rejected_at, last_rejected_reason FROM notify_organizations ORDER BY name');
        $cron = $n->runtime()->get(Runner::LAST_CRON);

        return $this->render($ctx, 'notifications/overview', [
            'title' => 'Mobile App Notification',
            'problems' => $n->settings->problems,
            'orgs' => $orgs,
            'devices' => $n->devices()->counts(),
            'last24' => $n->deliveries()->countsByState($now - 86400),
            'events24' => (int) $n->db->value('SELECT COUNT(*) FROM notify_events WHERE received_at >= ?', [$now - 86400]),
            'errors24' => $n->deliveries()->recentErrors($now, 86400),
            'backlog' => $n->deliveries()->backlogSeconds($now),
            'cronAge' => $cron === null ? null : max(0, $now - $cron['updated_at']),
            'issues' => $n->providerIssues()->open(),
            'now' => $now,
        ]);
    }

    public function setup(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $s = $n->settings;
        $root = (string) $ctx->config->get('root');
        return $this->render($ctx, 'notifications/setup', [
            'title' => 'Mobile app notification setup',
            'problems' => $s->problems,
            'checks' => [
                ['NOTIFY_WHATOMATE_URL', $s->whatomateUrl !== '', $s->whatomateUrl !== '' ? $s->whatomateUrl : 'not set'],
                ['NOTIFY_ENCRYPTION_KEY', $s->encryptionKey !== null, $s->encryptionKey !== null ? 'set (hidden)' : 'not set or invalid'],
                ['NOTIFY_EXPO_ALLOWED_PROJECT_IDS', $s->expoAllowedProjectIds !== [], $s->expoAllowedProjectIds !== [] ? implode(', ', $s->expoAllowedProjectIds) : 'not set (any project accepted outside production)'],
                ['NOTIFY_EXPO_ACCESS_TOKEN', true, $s->expoAccessToken !== null ? 'set (hidden)' : 'not set (optional; only needed if Expo push security is enabled)'],
                ['NOTIFY_TEST_PUSH_ALLOWED_INSTALLATIONS', true, $s->testPushInstallations !== [] ? count($s->testPushInstallations) . ' test phone(s)' : 'none (test alerts disabled)'],
            ],
            'apiUrl' => rtrim((string) $ctx->config->get('url'), '/') . '/api/notifications',
            'cronCommand' => PHP_BINARY !== '' && PHP_SAPI !== 'cli' ? '/usr/bin/php ' . $root . '/bin/notifications.php cron' : 'php bin/notifications.php cron',
            'appRoot' => $root,
            'migrated' => (bool) $n->db->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'notify_organizations'"),
        ]);
    }

    public function organizations(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $rows = $n->organizations()->listRows();
        $counts = [];
        foreach ($n->db->all('SELECT org_ref, COUNT(*) AS n FROM notify_events WHERE received_at >= ? GROUP BY org_ref', [$n->clock()->now() - 86400]) as $r) {
            $counts[(int) $r['org_ref']] = (int) $r['n'];
        }
        return $this->render($ctx, 'notifications/organizations', ['title' => 'Whatomate organizations', 'orgs' => $rows, 'counts' => $counts, 'problems' => $n->settings->problems]);
    }

    public function createOrganization(Context $ctx): Response
    {
        return $this->render($ctx, 'notifications/organization-new', ['title' => 'Add Whatomate organization', 'problems' => $ctx->notifications()->settings->problems]);
    }

    public function storeOrganization(Context $ctx): Response
    {
        $n = $ctx->notifications();
        [$data, $errors] = OrganizationRepository::validate($this->input($ctx, ['name', 'whatomate_org_id', 'api_key', 'preview', 'mask_phone_numbers', 'whatsapp_accounts']), true);
        if ($errors) {
            return $this->render($ctx, 'notifications/organization-new', ['title' => 'Add Whatomate organization', 'errors' => $errors, 'old' => $data + ['api_key' => ''], 'problems' => $n->settings->problems], 422);
        }
        try {
            $created = $n->organizations()->create($data, (int) $ctx->me()['id']);
        } catch (\DomainException $e) {
            return $this->render($ctx, 'notifications/organization-new', ['title' => 'Add Whatomate organization', 'errors' => ['whatomate_org_id' => $e->getMessage()], 'old' => $data + ['api_key' => ''], 'problems' => $n->settings->problems], 422);
        }
        $ctx->audit->record($ctx->me(), 'notify.organization.create', 'notify_organization', $created['id'], $data['name'], 'success', ['whatomate_org_id' => $data['whatomate_org_id'], 'api_key_saved' => $data['api_key'] !== null]);
        $ctx->flashSecret('notify_webhook_secret_' . $created['id'], $created['webhook_secret']);
        $ctx->flash('success', 'Organization added. Copy the webhook URL and signing secret into Whatomate now: the secret is shown only once.');
        return $ctx->redirect('/notifications/organizations/' . $created['id']);
    }

    public function showOrganization(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $id = (int) $ctx->request->params['id'];
        $org = $n->organizations()->findRow($id) ?? throw new NotFound();
        $now = $n->clock()->now();
        return $this->render($ctx, 'notifications/organization', [
            'title' => $org['name'],
            'org' => $org,
            'webhookUrl' => $n->webhookUrl((string) $org['webhook_id']),
            'secret' => $ctx->takeSecret('notify_webhook_secret_' . $id),
            'check' => $ctx->takeSecret('notify_check_' . $id),
            'stats' => [
                'events24' => (int) $n->db->value('SELECT COUNT(*) FROM notify_events WHERE org_ref = ? AND received_at >= ?', [$id, $now - 86400]),
                'events' => (int) $n->db->value('SELECT COUNT(*) FROM notify_events WHERE org_ref = ?', [$id]),
            ],
            'problems' => $n->settings->problems,
        ]);
    }

    public function updateOrganization(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $id = (int) $ctx->request->params['id'];
        $org = $n->organizations()->findRow($id) ?? throw new NotFound();
        [$data, $errors] = OrganizationRepository::validate($this->input($ctx, ['name', 'preview', 'mask_phone_numbers', 'whatsapp_accounts']), false);
        unset($errors['api_key']);
        if ($errors) {
            return $this->render($ctx, 'notifications/organization', [
                'title' => $org['name'], 'org' => $org, 'errors' => $errors, 'old' => $data,
                'webhookUrl' => $n->webhookUrl((string) $org['webhook_id']), 'secret' => null, 'check' => null,
                'stats' => ['events24' => 0, 'events' => 0], 'problems' => $n->settings->problems,
            ], 422);
        }
        $n->organizations()->updateSettings($id, $data);
        $n->directory()->forget();
        $ctx->audit->record($ctx->me(), 'notify.organization.update', 'notify_organization', $id, $data['name'], 'success', ['preview' => $data['preview'], 'mask_phone_numbers' => $data['mask_phone_numbers']]);
        $ctx->flash('success', 'Organization settings saved.');
        return $ctx->redirect('/notifications/organizations/' . $id);
    }

    public function updateApiKey(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $id = (int) $ctx->request->params['id'];
        $org = $n->organizations()->findRow($id) ?? throw new NotFound();
        $key = trim($ctx->request->input('api_key'));
        if (!preg_match('/^whm_[A-Za-z0-9]{32}$/', $key)) {
            $ctx->flash('error', 'That does not look like a Whatomate API key (whm_ followed by 32 letters and digits). Nothing was changed.');
            return $ctx->redirect('/notifications/organizations/' . $id);
        }
        try {
            $n->organizations()->setApiKey($id, $key);
        } catch (\DomainException $e) {
            $ctx->flash('error', $e->getMessage());
            return $ctx->redirect('/notifications/organizations/' . $id);
        }
        $n->directory()->forget();
        $ctx->audit->record($ctx->me(), 'notify.organization.api_key', 'notify_organization', $id, (string) $org['name']);
        $ctx->flash('success', 'Whatomate API key saved (ending ' . substr($key, -4) . '). Use "Check connection" to test it.');
        return $ctx->redirect('/notifications/organizations/' . $id);
    }

    public function rotateSecret(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $id = (int) $ctx->request->params['id'];
        $org = $n->organizations()->findRow($id) ?? throw new NotFound();
        $immediate = $ctx->request->input('immediate') === '1';
        try {
            $secret = $n->organizations()->rotateSecret($id, !$immediate);
        } catch (\DomainException $e) {
            $ctx->flash('error', $e->getMessage());
            return $ctx->redirect('/notifications/organizations/' . $id);
        }
        $ctx->audit->record($ctx->me(), 'notify.organization.rotate_secret', 'notify_organization', $id, (string) $org['name'], 'success', ['previous_kept_24h' => !$immediate]);
        $ctx->flashSecret('notify_webhook_secret_' . $id, $secret);
        $ctx->flash('success', $immediate
            ? 'New signing secret created. The old one stopped working immediately: paste the new one into Whatomate now.'
            : 'New signing secret created. The old one keeps working for 24 hours: paste the new one into Whatomate.');
        return $ctx->redirect('/notifications/organizations/' . $id);
    }

    public function checkOrganization(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $id = (int) $ctx->request->params['id'];
        $n->organizations()->findRow($id) ?? throw new NotFound();
        try {
            $org = $n->organizations()->load($id) ?? throw new NotFound();
            $result = $n->apiDirectory()->check($org);
            $message = sprintf('Connected to Whatomate: %d member(s) found, %d with a role. Phone numbers %s masked in alerts.', $result['members'], $result['roles'], $result['mask'] ? 'are' : 'are not');
            $n->directory()->forget();
            $ctx->flashSecret('notify_check_' . $id, 'ok|' . $message);
        } catch (DirectoryUnavailable $e) {
            $ctx->flashSecret('notify_check_' . $id, 'error|' . $e->getMessage());
        } catch (\RuntimeException $e) {
            $ctx->flashSecret('notify_check_' . $id, 'error|' . $e->getMessage());
        }
        return $ctx->redirect('/notifications/organizations/' . $id);
    }

    public function organizationStatus(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $id = (int) $ctx->request->params['id'];
        $org = $n->organizations()->findRow($id) ?? throw new NotFound();
        $status = $ctx->request->input('status') === 'active' ? 'active' : 'inactive';
        $n->organizations()->setStatus($id, $status);
        $ctx->audit->record($ctx->me(), 'notify.organization.' . ($status === 'active' ? 'activate' : 'deactivate'), 'notify_organization', $id, (string) $org['name']);
        $ctx->flash('success', $status === 'active' ? 'Organization activated: its webhooks create alerts again.' : 'Organization deactivated: its webhooks are rejected and no alerts are sent.');
        return $ctx->redirect('/notifications/organizations/' . $id);
    }

    public function devices(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $filter = in_array($ctx->request->query('filter'), ['active', 'inactive', 'all'], true) ? $ctx->request->query('filter') : 'active';
        $q = mb_substr($ctx->request->query('q'), 0, 100);
        $page = max(1, (int) $ctx->request->query('page', '1'));
        $result = $n->devices()->page($filter, $q, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        return $this->render($ctx, 'notifications/devices', [
            'title' => 'Registered phones',
            'rows' => $result['rows'], 'total' => $result['total'], 'filter' => $filter, 'q' => $q,
            'page' => $page, 'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'counts' => $n->devices()->counts(),
            'testable' => $n->settings->testPushInstallations,
            'problems' => $n->settings->problems,
        ]);
    }

    public function deactivateDevice(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $id = (int) $ctx->request->params['id'];
        $device = $n->devices()->find($id) ?? throw new NotFound();
        $n->devices()->deactivate($id, 'admin', $n->clock()->now());
        $ctx->audit->record($ctx->me(), 'notify.device.deactivate', 'notify_device', $id, (string) ($device['whatomate_user_email'] ?? $device['installation_id']));
        $ctx->flash('success', 'Alerts to that phone are stopped. It registers again automatically the next time its user opens Atlantic Chat while signed in.');
        return $ctx->redirect('/notifications/devices');
    }

    public function resumeDevice(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $id = (int) $ctx->request->params['id'];
        $device = $n->devices()->find($id) ?? throw new NotFound();
        if (!$n->devices()->reactivate($id, $n->clock()->now())) {
            $ctx->flash('error', 'Only phones stopped by a Developer can be resumed. For other phones, open Atlantic Chat on the phone while signed in so it registers again.');
            return $ctx->redirect('/notifications/devices?filter=inactive');
        }
        $ctx->audit->record($ctx->me(), 'notify.device.resume', 'notify_device', $id, (string) ($device['whatomate_user_email'] ?? $device['installation_id']));
        $ctx->flash('success', 'Alerts to that phone are resumed.');
        return $ctx->redirect('/notifications/devices');
    }

    public function deleteDevice(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $id = (int) $ctx->request->params['id'];
        $device = $n->devices()->find($id) ?? throw new NotFound();
        $n->devices()->delete($id);
        $ctx->audit->record($ctx->me(), 'notify.device.delete', 'notify_device', $id, (string) ($device['whatomate_user_email'] ?? $device['installation_id']));
        $ctx->flash('success', 'Phone removed. It registers again automatically the next time its user opens Atlantic Chat while signed in.');
        return $ctx->redirect('/notifications/devices?filter=inactive');
    }

    public function testPush(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $id = (int) $ctx->request->params['id'];
        $device = $n->devices()->find($id) ?? throw new NotFound();
        if (!in_array(strtolower((string) $device['installation_id']), $n->settings->testPushInstallations, true)) {
            $ctx->flash('error', 'Test alerts can only be sent to phones listed in NOTIFY_TEST_PUSH_ALLOWED_INSTALLATIONS.');
            return $ctx->redirect('/notifications/devices');
        }
        if ((int) $device['active'] !== 1) {
            $ctx->flash('error', 'That phone is inactive. Open Atlantic Chat on it while signed in so it registers again.');
            return $ctx->redirect('/notifications/devices');
        }
        $s = $n->settings;
        $result = $n->expo()->send([[
            'to' => (string) $device['expo_push_token'],
            'title' => 'Atlantic Chat test',
            'body' => 'Test alert sent from ' . $ctx->config->get('name') . '. Notifications work on this phone.',
            'data' => ['type' => 'test', 'v' => 1],
            'sound' => 'default',
            'priority' => 'high',
            'channelId' => $s->androidChannelId,
            'ttl' => 600,
        ]]);
        $ticket = $result->kind === ExpoResult::OK ? ($result->items[0] ?? null) : null;
        $ok = is_array($ticket) && ($ticket['status'] ?? null) === 'ok';
        $detail = $ok ? 'Expo accepted it (ticket ' . substr((string) ($ticket['id'] ?? ''), 0, 36) . ')' : ($result->errorCode ?? (is_array($ticket) ? (string) ($ticket['details']['error'] ?? $ticket['message'] ?? 'error') : 'error'));
        if (!$ok && $result->credentialProblem) {
            $n->providerIssues()->record((string) $result->errorCode, (string) $device['expo_project_id'], $result->errorMessage, $n->clock()->now());
        }
        $ctx->audit->record($ctx->me(), 'notify.device.test_push', 'notify_device', $id, (string) ($device['whatomate_user_email'] ?? $device['installation_id']), $ok ? 'success' : 'failure', ['result' => $detail]);
        $ctx->flash($ok ? 'success' : 'error', $ok ? 'Test alert sent: ' . $detail . '. It should appear on the phone within seconds.' : 'Test alert failed: ' . $detail . '.');
        return $ctx->redirect('/notifications/devices');
    }

    public function deliveries(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $org = $ctx->request->query('org');
        $state = in_array($ctx->request->query('state'), [EventRepository::PENDING, EventRepository::FANNED_OUT, EventRepository::EXPIRED, EventRepository::IGNORED, EventRepository::FAILED], true) ? $ctx->request->query('state') : '';
        $page = max(1, (int) $ctx->request->query('page', '1'));
        $result = $n->events()->recent(ctype_digit($org) ? (int) $org : null, $state, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        return $this->render($ctx, 'notifications/deliveries', [
            'title' => 'Alert deliveries',
            'rows' => $result['rows'], 'total' => $result['total'], 'page' => $page, 'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'org' => $org, 'state' => $state,
            'orgs' => $n->db->all('SELECT id, name FROM notify_organizations ORDER BY name'),
            'problems' => $n->settings->problems,
        ]);
    }

    public function showEvent(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $id = (int) $ctx->request->params['id'];
        $event = $n->db->one(
            'SELECT e.id, e.public_id, e.org_ref, o.name AS org_name, e.whatsapp_account, e.message_type, e.contact_id, e.received_at, e.state, e.attempts, e.recipients, e.last_error, e.processed_at
             FROM notify_events e JOIN notify_organizations o ON o.id = e.org_ref WHERE e.id = ?',
            [$id]
        ) ?? throw new NotFound();
        return $this->render($ctx, 'notifications/event', ['title' => 'Alert #' . $id, 'event' => $event, 'deliveries' => $n->deliveries()->forEvent($id), 'problems' => $n->settings->problems]);
    }

    public function issues(Context $ctx): Response
    {
        $n = $ctx->notifications();
        return $this->render($ctx, 'notifications/issues', [
            'title' => 'Push credential issues',
            'open' => $n->providerIssues()->open(),
            'resolved' => $n->providerIssues()->recentlyResolved(),
            'problems' => $n->settings->problems,
        ]);
    }

    public function resolveIssue(Context $ctx): Response
    {
        $n = $ctx->notifications();
        $code = mb_substr($ctx->request->input('code'), 0, 64);
        $scope = mb_substr($ctx->request->input('scope'), 0, 64);
        $count = $n->providerIssues()->resolve($code, $scope === '' ? null : $scope, $n->clock()->now());
        $ctx->audit->record($ctx->me(), 'notify.issue.resolve', 'notify_issue', null, $code, 'success', ['scope' => $scope, 'count' => $count]);
        $ctx->flash($count > 0 ? 'success' : 'info', $count > 0 ? 'Marked as fixed. It reappears if Expo reports the same problem again.' : 'Nothing to resolve.');
        return $ctx->redirect('/notifications/issues');
    }

    /** @return array<string,string> */
    private function input(Context $ctx, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = $ctx->request->input($k);
        }
        return $out;
    }

    private function render(Context $ctx, string $template, array $data, int $status = 200): Response
    {
        $tz = $ctx->timezone();
        $data['at'] = static fn (mixed $ts): string => $ts === null || (int) $ts <= 0 ? '' : Time::local(gmdate('Y-m-d H:i:s', (int) $ts), $tz);
        $data['ago'] = static function (mixed $seconds): string {
            if ($seconds === null) {
                return 'never';
            }
            $s = (int) $seconds;
            return match (true) {
                $s < 90 => $s . ' s ago',
                $s < 5400 => round($s / 60) . ' min ago',
                $s < 172800 => round($s / 3600) . ' h ago',
                default => round($s / 86400) . ' days ago',
            };
        };
        $data['stateLabels'] = [
            DeliveryRepository::QUEUED => 'Queued', DeliveryRepository::RETRY => 'Retrying', DeliveryRepository::ACCEPTED_EXPO => 'Sent to Expo',
            DeliveryRepository::ACCEPTED_PLATFORM => 'Delivered to Google/Apple', DeliveryRepository::FAILED => 'Failed',
            DeliveryRepository::SUPPRESSED => 'Not sent', DeliveryRepository::UNKNOWN => 'Unknown',
        ];
        $data['maxBatch'] = ExpoPushClient::MAX_MESSAGES;
        return $ctx->render($template, $data, $status);
    }
}
