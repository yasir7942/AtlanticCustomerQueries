<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\NotFound;
use App\Http\Response;
use App\Notifications\Organizations\Organization;
use App\Notifications\Webhook\SignatureVerifier;
use App\Support\Time;
use App\Support\XlsxWriter;
use App\WatomateReport\OrgState;
use App\WatomateReport\Period;
use App\WatomateReport\ReportApiError;
use App\WatomateReport\ReportFilter;
use App\WatomateReport\ReportQuery;
use App\WatomateReport\ReportServices;

/**
 * Watomate Report: WhatsApp campaign and customer engagement analytics from Whatomate.
 * Developers and Directors view the reports (including customer names, numbers and messages);
 * only Developers see and change the connection settings, run syncs and webhook tests.
 */
final class WatomateReportController
{
    private const PER_PAGE = 50;

    // ---------------------------------------------------------------- pages

    public function dashboard(Context $ctx): Response
    {
        return $this->guard($ctx) ?? $this->page($ctx, 'dashboard', 'Watomate Report', function (ReportQuery $q, Period $p, ReportFilter $f, array $base) use ($ctx): array {
            $prev = $q->campaignSummary($p->prevStart, $p->prevEnd, $f);
            return [
                'summary' => $q->campaignSummary($p->start, $p->end, $f),
                'prev' => $prev,
                'messages' => $q->messageSummary($p->start, $p->end, $f),
                'prevMessages' => $q->messageSummary($p->prevStart, $p->prevEnd, $f),
                'inOut' => $q->dailyInOut($p, $f),
                'activity' => $q->dailyCampaignActivity($p, $f),
                'responseTimes' => $q->campaignResponseTimes($p->start, $p->end, $f),
                'topCampaigns' => $q->campaignRows($p->start, $p->end, $f, 'replies', 10, 0)['rows'],
                'templates' => $q->templatePerformance($p->start, $p->end, $f, 8),
            ];
        });
    }

    public function campaigns(Context $ctx): Response
    {
        return $this->guard($ctx) ?? $this->page($ctx, 'campaigns', 'Campaign reports', function (ReportQuery $q, Period $p, ReportFilter $f) use ($ctx): array {
            $sort = (string) $ctx->request->query('sort', 'date');
            $sort = isset(ReportQuery::CAMPAIGN_SORTS[$sort]) ? $sort : 'date';
            $page = max(1, (int) $ctx->request->query('page', '1'));
            $result = $q->campaignRows($p->start, $p->end, $f, $sort, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            return [
                'rows' => $result['rows'], 'total' => $result['total'], 'page' => $page, 'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
                'sort' => $sort, 'summary' => $q->campaignSummary($p->start, $p->end, $f),
                'comparison' => $q->campaignRows($p->start, $p->end, $f, 'date', 15, 0)['rows'],
            ];
        });
    }

    public function campaign(Context $ctx): Response
    {
        if ($r = $this->guard($ctx)) {
            return $r;
        }
        $q = new ReportQuery($ctx->db);
        $campaign = $q->campaign((int) $ctx->request->params['id']) ?? throw new NotFound();
        $f = ReportFilter::fromQuery($ctx->request->query);
        $f = new ReportFilter(org: (int) $campaign['org_ref'], campaign: (int) $campaign['id'], q: $f->q, engagement: $f->engagement);
        $page = max(1, (int) $ctx->request->query('page', '1'));
        $rows = $q->engagementRows('', '', $f, self::PER_PAGE, ($page - 1) * self::PER_PAGE, false);
        return $ctx->render('watomate-report/campaign', $this->common($ctx) + [
            'title' => $campaign['name'] . ' · Campaign report',
            'campaign' => $campaign, 'filter' => $f, 'rows' => $rows['rows'], 'total' => $rows['total'], 'page' => $page,
            'pages' => max(1, (int) ceil($rows['total'] / self::PER_PAGE)),
            'responseTimes' => $q->campaignResponseTimes('', '', $f, (int) $campaign['id']),
        ]);
    }

    public function engagement(Context $ctx): Response
    {
        return $this->guard($ctx) ?? $this->page($ctx, 'engagement', 'Customer engagement', function (ReportQuery $q, Period $p, ReportFilter $f) use ($ctx): array {
            $page = max(1, (int) $ctx->request->query('page', '1'));
            $result = $q->engagementRows($p->start, $p->end, $f, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            return [
                'rows' => $result['rows'], 'total' => $result['total'], 'page' => $page, 'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
                'summary' => $q->campaignSummary($p->start, $p->end, $f),
            ];
        });
    }

    public function organization(Context $ctx): Response
    {
        return $this->guard($ctx) ?? $this->page($ctx, 'organization', 'Organization engagement', function (ReportQuery $q, Period $p, ReportFilter $f) use ($ctx): array {
            $now = $ctx->notifications()->clock()->now();
            return [
                'summary' => $q->engagementSummary($p, $f, $now),
                'prev' => $q->messageSummary($p->prevStart, $p->prevEnd, $f),
                'trend' => $q->engagementTrend($p, $f),
                'responseTimes' => $q->messageResponseTimes($p->start, $p->end, $f),
                'mostEngaged' => $q->mostEngaged($p->start, $p->end, $f, 10),
                'declining' => $q->declining($p, $f, 15),
                'byCampaign' => $q->campaignRows($p->start, $p->end, $f, 'replies', 15, 0)['rows'],
                'byTemplate' => $q->templatePerformance($p->start, $p->end, $f, 15),
                'byOrg' => $q->organizationBreakdown($p->start, $p->end, $f),
            ];
        });
    }

    public function customer(Context $ctx): Response
    {
        if ($r = $this->guard($ctx)) {
            return $r;
        }
        $row = $ctx->db->one('SELECT org_ref, contact_id FROM wr_contacts WHERE id = ?', [(int) $ctx->request->params['id']]) ?? throw new NotFound();
        $q = new ReportQuery($ctx->db);
        $contact = $q->contact((int) $row['org_ref'], (string) $row['contact_id']) ?? throw new NotFound();
        $page = max(1, (int) $ctx->request->query('page', '1'));
        $messages = $q->contactMessages((int) $row['org_ref'], (string) $row['contact_id'], 100, ($page - 1) * 100);
        return $ctx->render('watomate-report/customer', $this->common($ctx) + [
            'title' => ($contact['name'] !== '' ? $contact['name'] : $contact['phone']) . ' · Customer',
            'contact' => $contact, 'sends' => $q->contactSends((int) $row['org_ref'], (string) $row['contact_id']),
            'messages' => $messages['rows'], 'total' => $messages['total'], 'page' => $page, 'pages' => max(1, (int) ceil($messages['total'] / 100)),
        ]);
    }

    /** Re-read one customer's history from Whatomate now (read-only; never marks chats read). */
    public function refreshCustomer(Context $ctx): Response
    {
        if ($r = $this->guard($ctx)) {
            return $r;
        }
        $id = (int) $ctx->request->params['id'];
        $row = $ctx->db->one('SELECT org_ref, contact_id FROM wr_contacts WHERE id = ?', [$id]) ?? throw new NotFound();
        $limit = (new \App\Support\RateLimiter($ctx->db))->hit('wr-refresh|' . $ctx->me()['id'], 20, 300);
        if (!$limit['allowed']) {
            $ctx->flash('error', 'Too many refreshes. Try again in a few minutes.');
            return $ctx->redirect('/watomate-report/customers/' . $id);
        }
        try {
            $org = $this->org($ctx, (int) $row['org_ref']);
            $n = $this->services($ctx)->syncer()->syncContactHistory($org, (string) $row['contact_id']);
            $ctx->flash('success', sprintf('Conversation refreshed from Whatomate (%d message%s read).', $n, $n === 1 ? '' : 's'));
        } catch (ReportApiError $e) {
            $ctx->flash('error', $e->getMessage());
        }
        return $ctx->redirect('/watomate-report/customers/' . $id);
    }

    // ---------------------------------------------------------------- exports

    public function exportCampaigns(Context $ctx): Response
    {
        if ($r = $this->guard($ctx)) {
            return $r;
        }
        [$p, $f] = $this->filters($ctx);
        $rows = (new ReportQuery($ctx->db))->campaignRows($p->start, $p->end, $f, 'date', 10000, 0)['rows'];
        $tz = $ctx->timezone();
        $head = ['Campaign', 'Campaign ID', 'Organization', 'WhatsApp account', 'Template', 'Status', 'Campaign date (' . $tz . ')', 'Recipients', 'Sent', 'Delivered', 'Read', 'Failed',
            'Campaign replies', 'Unique customers replied', 'Customers who did not reply', 'Replies in existing conversations (not counted)', 'Response rate %', 'Delivery rate %', 'Read rate %', 'Engagement rate %', 'Average first reply (minutes)', 'Reply data'];
        $out = [];
        foreach ($rows as $c) {
            $synced = $c['recipients_synced_at'] !== null;
            $out[] = [$c['name'], $c['campaign_id'], $c['org_name'], $c['whatsapp_account'], $c['template_name'], $c['status'], Time::local($c['campaign_date'], $tz, 'Y-m-d H:i'),
                (int) $c['total_recipients'], (int) $c['sent_count'], (int) $c['delivered_count'], (int) $c['read_count'], (int) $c['failed_count'],
                $synced ? (int) $c['replies'] : '', $synced ? (int) $c['repliers'] : '', $synced ? $c['non_responders'] : '', $synced ? (int) $c['existing'] : '',
                self::pct($c['response_rate']), self::pct($c['delivery_rate']), self::pct($c['read_rate']), self::pct($c['engagement_rate']),
                $c['avg_response'] !== null ? round((float) $c['avg_response'] / 60, 1) : '', $synced ? 'available' : 'not yet synced'];
        }
        return $this->download($ctx, 'watomate-campaigns-' . $p->from . '-to-' . $p->to, 'Campaigns', $head, $out, 'campaigns', $p);
    }

    public function exportEngagement(Context $ctx): Response
    {
        if ($r = $this->guard($ctx)) {
            return $r;
        }
        [$p, $f] = $this->filters($ctx);
        $campaignId = $ctx->request->params['id'] ?? null;
        $q = new ReportQuery($ctx->db);
        if ($campaignId !== null) {
            $campaign = $q->campaign((int) $campaignId) ?? throw new NotFound();
            $f = new ReportFilter(org: (int) $campaign['org_ref'], campaign: (int) $campaign['id'], q: $f->q, engagement: $f->engagement);
        }
        $rows = $q->engagementRows($p->start, $p->end, $f, 50000, 0, $campaignId === null)['rows'];
        $tz = $ctx->timezone();
        $t = static fn (?string $v): string => $v === null ? '' : Time::local($v, $tz, 'Y-m-d H:i:s');
        $head = ['Campaign', 'Campaign ID', 'Template', 'Organization', 'Customer', 'Phone', 'Send status', 'Sent (' . $tz . ')', 'Delivered', 'Read', 'Engagement',
            'Reply source', 'Replies', 'First reply', 'Minutes to first reply', 'Last reply', 'Ongoing conversation', 'First reply text', 'Send error'];
        $out = [];
        foreach ($rows as $r) {
            $out[] = [$r['campaign_name'], $r['wa_campaign_id'], $r['template_name'], $r['org_name'], $r['customer_name'], $r['customer_phone'], $r['status'],
                $t($r['sent_at']), $t($r['delivered_at']), $t($r['read_at']), $r['engagement'], self::sourceLabel($r['reply_source']), (int) $r['reply_count'],
                $t($r['first_reply_at']), $r['response_seconds'] !== null ? round((int) $r['response_seconds'] / 60, 1) : '', $t($r['last_reply_at']),
                (int) $r['ongoing'] === 1 ? 'yes' : 'no', (string) ($r['first_reply_text'] ?? ''), (string) ($r['error_message'] ?? '')];
        }
        return $this->download($ctx, 'watomate-engagement-' . ($campaignId !== null ? 'campaign-' . (int) $campaignId : $p->from . '-to-' . $p->to), 'Engagement', $head, $out, 'engagement', $p);
    }

    public function exportOrganization(Context $ctx): Response
    {
        if ($r = $this->guard($ctx)) {
            return $r;
        }
        [$p, $f] = $this->filters($ctx);
        $q = new ReportQuery($ctx->db);
        $s = $q->engagementSummary($p, $f, $ctx->notifications()->clock()->now());
        $out = [['Summary', $p->label(), '', '', ''],
            ['Unique customers contacted', $s['contacted'], '', '', ''], ['Customer messages received', $s['inbound'], '', '', ''],
            ['Unique customers who wrote', $s['repliers'], '', '', ''], ['Contacted, never replied', $s['never_replied'], '', '', ''],
            ['First-time customers', $s['first_time'], '', '', ''], ['Returning customers', $s['returning'], '', '', ''],
            ['Repeat customers (2+ days)', $s['repeat'], '', '', ''], ['Average messages per customer', $s['avg_replies'] ?? '', '', '', ''],
            ['Average response time (minutes)', $s['avg_response'] !== null ? round($s['avg_response'] / 60, 1) : '', '', '', ''], ['', '', '', '', ''],
            ['Period (' . $f->granularity . ')', 'Customer messages', 'Business messages', 'Customers who wrote', 'New customers']];
        foreach ($q->engagementTrend($p, $f) as $label => $v) {
            $out[] = [$label, $v['in'], $v['out'], $v['repliers'], $v['new']];
        }
        return $this->download($ctx, 'watomate-organization-engagement-' . $p->from . '-to-' . $p->to, 'Engagement', ['Metric', 'Value', '', '', ''], $out, 'organization', $p);
    }

    // ---------------------------------------------------------------- connection & API settings (Developers)

    public function connection(Context $ctx): Response
    {
        $services = $this->services($ctx);
        $installed = $services->installed();
        $n = $ctx->notifications();
        $orgs = [];
        if ($installed && $n->settings->isConfigured()) {
            $state = $services->state();
            foreach ($n->db->all('SELECT id, name, status, api_key_last4, webhook_id, last_event_at, last_test_at, last_rejected_at, last_rejected_reason FROM notify_organizations ORDER BY name') as $o) {
                $orgs[] = $o + [
                    'state' => $state->get((int) $o['id']),
                    'runs' => $state->recentRuns((int) $o['id'], 8),
                    'webhook_url' => $n->webhookUrl((string) $o['webhook_id']),
                    'pending' => $services->syncer()->pendingContacts((int) $o['id'], $state->get((int) $o['id'])),
                    'coverage' => (new ReportQuery($ctx->db))->coverage((int) $o['id']),
                    'check' => $ctx->takeSecret('wr_check_' . $o['id']),
                ];
            }
        }
        return $ctx->render('watomate-report/connection', $this->common($ctx) + [
            'title' => 'Connection & API settings · Watomate Report',
            'installed' => $installed, 'configured' => $n->settings->isConfigured(), 'problems' => $n->settings->problems,
            'orgs' => $orgs, 'whatomateUrl' => $n->settings->whatomateUrl, 'errors' => self::takeErrors($ctx),
            'root' => (string) $ctx->config->get('root'),
        ]);
    }

    public function testConnection(Context $ctx): Response
    {
        $org = $this->org($ctx, (int) $ctx->request->params['id']);
        $api = $this->services($ctx)->client();
        $lines = [];
        $ok = true;
        $checks = [
            'Campaigns (campaigns:read)' => static fn () => $api->campaigns($org, 1)['total'] . ' campaign(s)',
            'Contacts (contacts:read)' => static fn () => $api->contacts($org, 1)['total'] . ' contact(s)',
            'Webhooks (webhooks:read, optional)' => static fn () => count($api->webhooks($org)) . ' webhook(s)',
        ];
        foreach ($checks as $label => $fn) {
            try {
                $lines[] = '✓ ' . $label . ': ' . $fn();
            } catch (ReportApiError $e) {
                $optional = str_contains($label, 'optional');
                $ok = $ok && $optional;
                $lines[] = ($optional ? '! ' : '✗ ') . $label . ': ' . $e->getMessage();
            }
        }
        $ctx->flashSecret('wr_check_' . $org->id, ($ok ? 'ok' : 'error') . '|' . implode("\n", $lines));
        $ctx->audit->record($ctx->me(), 'watomate_report.test', 'notify_organization', $org->id, $org->displayName, $ok ? 'success' : 'failure');
        return $ctx->redirect('/watomate-report/connection');
    }

    public function syncNow(Context $ctx): Response
    {
        $org = $this->org($ctx, (int) $ctx->request->params['id']);
        if (PHP_SAPI !== 'cli') {
            @set_time_limit(60);
        }
        $result = $this->services($ctx)->syncer()->syncOrg($org, 25, 'manual');
        $ctx->audit->record($ctx->me(), 'watomate_report.sync', 'notify_organization', $org->id, $org->displayName, ($result['ok'] ?? false) ? 'success' : 'failure');
        if (isset($result['skipped'])) {
            $ctx->flash('info', $result['skipped'] === 'locked' ? 'A sync for this organization is already running. Try again in a minute.' : 'The report is switched off for this organization.');
        } elseif ($result['ok']) {
            $ctx->flash('success', sprintf('Sync done: %d campaign(s), %d recipient row(s), %d contact(s), %d message(s) read in %d API call(s).%s',
                $result['campaigns'], $result['recipients'], $result['contacts'], $result['messages'], $result['api_calls'], $result['complete'] ? '' : ' More data is waiting; the cron job (or another click) continues where this stopped.'));
        } else {
            $ctx->flash('error', 'Sync failed: ' . $result['error']);
        }
        return $ctx->redirect('/watomate-report/connection');
    }

    public function saveSettings(Context $ctx): Response
    {
        $org = $this->org($ctx, (int) $ctx->request->params['id']);
        [$values, $errors] = OrgState::validate($ctx->request->post);
        if ($errors !== []) {
            $ctx->session->set('wr_errors', [$org->id => $errors]);
            $ctx->flash('error', 'Please correct the highlighted settings.');
            return $ctx->redirect('/watomate-report/connection');
        }
        $services = $this->services($ctx);
        $before = $services->state()->get($org->id);
        $services->state()->set($org->id, $values);
        $recalc = (int) $before['attribution_hours'] !== $values['attribution_hours'] || (int) $before['conversation_hours'] !== $values['conversation_hours'];
        if ($recalc) {
            $services->attribution()->all($org->id, $values['attribution_hours'], $values['conversation_hours']);
        }
        if ((int) $before['store_text'] === 1 && $values['store_text'] === 0) {
            $ctx->db->run('UPDATE wr_messages SET content = NULL WHERE org_ref = ?', [$org->id]);
        }
        $ctx->audit->record($ctx->me(), 'watomate_report.settings', 'notify_organization', $org->id, $org->displayName, 'success', $values);
        $ctx->flash('success', 'Report settings saved' . ($recalc ? ' and replies re-attributed with the new windows.' : '.'));
        return $ctx->redirect('/watomate-report/connection');
    }

    /** Look up this application's webhook in Whatomate (GET /api/webhooks): registered, active, which events. */
    public function checkWebhook(Context $ctx): Response
    {
        $org = $this->org($ctx, (int) $ctx->request->params['id']);
        $services = $this->services($ctx);
        $result = $this->findWebhook($ctx, $org);
        $services->state()->set($org->id, ['webhook_check_json' => json_encode($result), 'webhook_check_at' => utc_now()]);
        $ctx->audit->record($ctx->me(), 'watomate_report.webhook_check', 'notify_organization', $org->id, $org->displayName, $result['ok'] ? 'success' : 'failure');
        return $ctx->redirect('/watomate-report/connection');
    }

    /**
     * Ask Whatomate to send its signed "test" event to this application's webhook, then report whether
     * it arrived. Falls back to a local signature self-test when Whatomate's webhook list is not readable.
     */
    public function testWebhook(Context $ctx): Response
    {
        $org = $this->org($ctx, (int) $ctx->request->params['id']);
        $n = $ctx->notifications();
        $before = (int) ($n->db->value('SELECT last_test_at FROM notify_organizations WHERE id = ?', [$org->id]) ?? 0);
        $found = $this->findWebhook($ctx, $org);
        $lines = [];
        $ok = false;
        if ($found['uuid'] !== null) {
            try {
                $this->services($ctx)->client()->testWebhook($org, $found['uuid']);
                $after = (int) ($n->db->value('SELECT last_test_at FROM notify_organizations WHERE id = ?', [$org->id]) ?? 0);
                $ok = $after > $before || $after >= $n->clock()->now() - 30;
                $lines[] = $ok ? '✓ Whatomate sent a signed test event and this application accepted it.' : '! Whatomate says the test was sent, but it has not arrived here yet. Check the webhook URL and secret.';
            } catch (ReportApiError $e) {
                $lines[] = '✗ Whatomate could not deliver the test event: ' . $e->getMessage() . ' (Whatomate returns this when this application rejected or did not answer the request.)';
            }
        } else {
            $lines[] = '! ' . $found['message'];
        }
        // Local self-test: the saved secret can be decrypted and signatures verify.
        $sample = (string) json_encode(['event' => 'report.self_test', 'timestamp' => gmdate('c'), 'data' => []]);
        $selfOk = $org->webhookSecrets !== [] && SignatureVerifier::verify($sample, SignatureVerifier::sign($sample, $org->webhookSecrets[0]), $org->webhookSecrets);
        $lines[] = ($selfOk ? '✓' : '✗') . ' Local check: the saved webhook secret ' . ($selfOk ? 'is readable and signatures verify.' : 'could not be used. Check NOTIFY_ENCRYPTION_KEY.');
        $ctx->flashSecret('wr_check_' . $org->id, ($ok && $selfOk ? 'ok' : 'error') . '|' . implode("\n", $lines));
        $ctx->audit->record($ctx->me(), 'watomate_report.webhook_test', 'notify_organization', $org->id, $org->displayName, $ok ? 'success' : 'failure');
        return $ctx->redirect('/watomate-report/connection');
    }

    public function recalculate(Context $ctx): Response
    {
        $org = $this->org($ctx, (int) $ctx->request->params['id']);
        $services = $this->services($ctx);
        $s = $services->state()->get($org->id);
        $services->attribution()->linkContacts($org->id);
        $services->attribution()->all($org->id, (int) $s['attribution_hours'], (int) $s['conversation_hours']);
        $ctx->audit->record($ctx->me(), 'watomate_report.recalculate', 'notify_organization', $org->id, $org->displayName);
        $ctx->flash('success', 'Replies re-attributed for every campaign of ' . $org->displayName . '.');
        return $ctx->redirect('/watomate-report/connection');
    }

    // ---------------------------------------------------------------- helpers

    /** @return array{ok: bool, uuid: ?string, message: string, active?: bool, events?: list<string>, missing?: list<string>} */
    private function findWebhook(Context $ctx, Organization $org): array
    {
        $url = $ctx->notifications()->webhookUrl($org->webhookId);
        try {
            $hooks = $this->services($ctx)->client()->webhooks($org);
        } catch (ReportApiError $e) {
            return ['ok' => false, 'uuid' => null, 'message' => 'Could not read Whatomate\'s webhook list: ' . $e->getMessage() . ' The API key needs webhooks:read for this check.'];
        }
        foreach ($hooks as $h) {
            $hookUrl = is_string($h['url'] ?? null) ? $h['url'] : '';
            if ($hookUrl === $url || str_ends_with(rtrim($hookUrl, '/'), '/v1/webhooks/whatomate/' . $org->webhookId)) {
                $events = array_values(array_filter(is_array($h['events'] ?? null) ? $h['events'] : [], 'is_string'));
                $missing = array_values(array_diff(['message.incoming', 'message.outgoing'], $events));
                $active = ($h['is_active'] ?? false) === true;
                $hasSecret = ($h['has_secret'] ?? false) === true;
                $message = sprintf('Found in Whatomate as "%s": %s, events: %s.%s%s', mb_substr((string) ($h['name'] ?? ''), 0, 80), $active ? 'active' : 'INACTIVE',
                    $events === [] ? 'none' : implode(', ', $events), $hasSecret ? '' : ' No signing secret is set in Whatomate, so this application rejects its events.',
                    in_array('message.outgoing', $missing, true) ? ' Optional: also tick "Message Outgoing" so business replies appear here immediately (they are otherwise read by the sync).' : '');
                return ['ok' => $active && $hasSecret && !in_array('message.incoming', $missing, true), 'uuid' => is_string($h['id'] ?? null) ? $h['id'] : null,
                    'message' => $message, 'active' => $active, 'events' => $events, 'missing' => $missing];
            }
        }
        return ['ok' => false, 'uuid' => null, 'message' => 'This application\'s webhook URL is not registered in Whatomate for this organization. Add it in Whatomate → Settings → Webhooks: ' . $url];
    }

    private function services(Context $ctx): ReportServices
    {
        return new ReportServices($ctx->notifications());
    }

    private function org(Context $ctx, int $id): Organization
    {
        $n = $ctx->notifications();
        if (!$n->settings->isConfigured() || !$this->services($ctx)->installed()) {
            throw new NotFound();
        }
        return $n->organizations()->load($id) ?? throw new NotFound();
    }

    /** Setup page when the database tables or the notification settings are missing. */
    private function guard(Context $ctx): ?Response
    {
        if (!$this->services($ctx)->installed()) {
            return $ctx->render('watomate-report/setup', $this->common($ctx) + ['title' => 'Watomate Report', 'reason' => 'tables', 'configured' => $ctx->notifications()->settings->isConfigured()]);
        }
        return null;
    }

    /** @return array{0: Period, 1: ReportFilter} */
    private function filters(Context $ctx): array
    {
        return [Period::fromQuery($ctx->request->query, $ctx->timezone()), ReportFilter::fromQuery($ctx->request->query)];
    }

    /** @return array<string, mixed> */
    private function common(Context $ctx): array
    {
        return ['tab' => '', 'canManage' => $ctx->can('watomate_report.manage')];
    }

    private function page(Context $ctx, string $tab, string $title, callable $build): Response
    {
        [$p, $f] = $this->filters($ctx);
        $q = new ReportQuery($ctx->db);
        $data = $build($q, $p, $f, []);
        return $ctx->render('watomate-report/' . $tab, [
            'title' => $title, 'tab' => $tab, 'canManage' => $ctx->can('watomate_report.manage'),
            'period' => $p, 'filter' => $f, 'orgs' => $q->organizations(), 'campaignOptions' => $q->campaignOptions($f->org),
            'templateOptions' => $q->templateOptions($f->org), 'accountOptions' => $q->accountOptions($f->org), 'coverage' => $q->coverage($f->org),
        ] + $data);
    }

    /**
     * @param list<string> $head
     * @param list<list<mixed>> $rows
     */
    private function download(Context $ctx, string $base, string $sheet, array $head, array $rows, string $what, Period $p): Response
    {
        $format = $ctx->request->query('format') === 'xlsx' ? 'xlsx' : 'csv';
        $ctx->audit->record($ctx->me(), 'watomate_report.export', 'watomate_report', null, $what . ' ' . $format, 'success', ['from' => $p->from, 'to' => $p->to, 'rows' => count($rows)]);
        if ($format === 'xlsx') {
            $xlsx = new XlsxWriter($sheet);
            $xlsx->addHeader($head);
            foreach ($rows as $r) {
                $xlsx->addRow($r);
            }
            return Response::download($xlsx->build(), $base . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        }
        $out = fopen('php://temp', 'w+b');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $head, ',', '"', '\\');
        foreach ($rows as $r) {
            fputcsv($out, array_map(static fn ($v) => is_string($v) ? InboxController::csvSafe($v) : $v, $r), ',', '"', '\\');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return Response::download($csv, $base . '.csv', 'text/csv; charset=utf-8');
    }

    /** @return array<int, array<string, string>> */
    private static function takeErrors(Context $ctx): array
    {
        $errors = $ctx->session->get('wr_errors');
        $ctx->session->remove('wr_errors');
        return is_array($errors) ? $errors : [];
    }

    public static function pct(?float $v): string
    {
        return $v === null ? '' : (string) round($v * 100, 1);
    }

    public static function sourceLabel(?string $source): string
    {
        return match ($source) {
            'reply_to' => 'Replied to the campaign message',
            'after_send' => 'First message after the campaign',
            'existing_conversation' => 'Already chatting (not counted)',
            default => '',
        };
    }
}
