<?php
use App\Support\Time;
use App\WatomateReport\OrgState;

/** @var list<array> $orgs @var bool $installed @var bool $configured */
$tz = $ctx->timezone();
$local = static fn (?string $utc): string => $utc ? Time::local($utc, $tz) : '—';
$localTs = static fn ($ts): string => $ts ? Time::local(gmdate('Y-m-d H:i:s', (int) $ts), $tz) : '—';
$ago = static function (?string $utc): ?int {
    return $utc ? max(0, time() - (int) strtotime($utc . ' UTC')) : null;
};
?>
<?= $view->partial('watomate-report/tabs', ['ctx' => $ctx, 'tab' => 'connection', 'canManage' => true,
    'heading' => 'Connection & API settings', 'intro' => 'The report reuses the Whatomate connection of Mobile App Notification → Organizations: the same API key (stored encrypted), webhook URL and signing secret. Nothing here is sent to the browser except the last 4 characters of the key.']) ?>

<?php if (!$installed): ?>
    <div class="alert alert-error" role="alert"><strong>The report's database tables do not exist yet.</strong> Run the SQL from <code>database/migrations/005_watomate_report.sql</code> in phpMyAdmin (or <code>php bin/migrate.php</code>), then reload this page.</div>
<?php elseif (!$configured): ?>
    <div class="alert alert-error" role="alert"><strong>The Whatomate connection is not configured.</strong> <?= e(implode(' ', $problems)) ?> <a href="<?= e($ctx->url('/notifications/setup')) ?>">Open the setup checklist</a></div>
<?php elseif ($orgs === []): ?>
    <div class="empty"><h2 class="h3">No Whatomate organization yet</h2><p>Add one on <a href="<?= e($ctx->url('/notifications/organizations')) ?>">Mobile App Notification → Organizations</a> with an API key; the report uses the same connection.</p></div>
<?php endif; ?>

<?php foreach ($orgs as $o):
    $st = $o['state'];
    $syncAge = $ago($st['last_ok_at']);
    $syncOk = $st['last_ok_at'] !== null && ($st['last_error_at'] === null || $st['last_ok_at'] >= $st['last_error_at']);
    $hookAge = $ago($st['last_webhook_at']);
    $check = $o['check'] !== null ? explode('|', $o['check'], 2) : null;
    $wh = $st['webhook_check_json'] ? json_decode((string) $st['webhook_check_json'], true) : null;
    $errs = $errors[$o['id']] ?? [];
    $val = static fn (string $k) => $st[$k] ?? OrgState::DEFAULTS[$k];
    ?>
<section class="panel wr-org" aria-labelledby="org-<?= e($o['id']) ?>">
    <div class="panel-head">
        <h2 id="org-<?= e($o['id']) ?>" class="h3"><?= e($o['name']) ?>
            <?php if ($o['status'] !== 'active'): ?><span class="status status-warn">Organization inactive</span><?php endif; ?>
            <?php if ((int) $st['enabled'] !== 1): ?><span class="status status-off">Report off</span><?php endif; ?>
        </h2>
        <a class="small" href="<?= e($ctx->url('/notifications/organizations/' . $o['id'])) ?>">Edit API key / webhook secret</a>
    </div>

    <div class="wr-status-grid">
        <div class="wr-status">
            <span class="kpi-label">API connection</span>
            <?php if ($o['api_key_last4'] === null): ?>
                <span class="status status-error">No API key</span>
            <?php elseif ($st['last_ok_at'] === null && $st['last_error'] === null): ?>
                <span class="status status-off">Not synced yet</span>
            <?php elseif ($syncOk): ?>
                <span class="status status-ok">Connected</span>
            <?php else: ?>
                <span class="status status-error">Error</span>
            <?php endif; ?>
            <span class="sub">Key ••••<?= e($o['api_key_last4'] ?? '----') ?> · <?= e($whatomateUrl) ?></span>
        </div>
        <div class="wr-status">
            <span class="kpi-label">Last successful sync</span>
            <strong><?= e($local($st['last_ok_at'])) ?></strong>
            <span class="sub"><?= $syncAge !== null && $syncAge > 3600 ? '<span class="status status-warn">over an hour ago — is the cron job running?</span>' : 'Campaigns read ' . e($local($st['campaigns_synced_at'])) ?></span>
        </div>
        <div class="wr-status">
            <span class="kpi-label">Webhook</span>
            <?php if ($st['last_webhook_at'] !== null && $hookAge !== null && $hookAge < 7 * 86400): ?>
                <span class="status status-ok">Receiving</span>
            <?php elseif ($o['last_rejected_at'] && (int) $o['last_rejected_at'] > (int) $o['last_event_at']): ?>
                <span class="status status-error">Rejecting (<?= e($o['last_rejected_reason']) ?>)</span>
            <?php else: ?>
                <span class="status status-warn">No recent events</span>
            <?php endif; ?>
            <span class="sub">Last event <?= e($local($st['last_webhook_at'])) ?><?= $st['last_webhook_event'] ? ' (' . e($st['last_webhook_event']) . ')' : '' ?> · last test <?= e($localTs($o['last_test_at'])) ?></span>
        </div>
        <div class="wr-status">
            <span class="kpi-label">Data collected</span>
            <strong><?= e(number_format((int) $o['coverage']['campaigns'])) ?> campaigns · <?= e(number_format((int) $o['coverage']['messages'])) ?> messages</strong>
            <span class="sub"><?= e(number_format((int) $o['coverage']['contacts'])) ?> customers<?= $o['pending'] > 0 ? ' · history waiting for ' . e(number_format($o['pending'])) . ' customer(s)' : ' · history up to date' ?><?= (int) $st['contacts_backfilled'] !== 1 ? ' · first contact pass in progress' : '' ?></span>
        </div>
    </div>

    <?php if ($check !== null): ?>
        <div class="alert <?= $check[0] === 'ok' ? 'alert-success' : 'alert-error' ?> wr-pre" role="status"><?= nl2br(e($check[1] ?? '')) ?></div>
    <?php endif; ?>
    <?php if ($st['last_error'] !== null && !$syncOk): ?>
        <div class="alert alert-error" role="alert"><strong>Last sync error (<?= e($local($st['last_error_at'])) ?>):</strong> <?= e($st['last_error']) ?></div>
    <?php endif; ?>
    <?php if ($st['last_webhook_error'] !== null && $st['last_webhook_error_at'] !== null && $ago($st['last_webhook_error_at']) < 7 * 86400): ?>
        <div class="alert alert-warning" role="status"><strong>Webhook problem (<?= e($local($st['last_webhook_error_at'])) ?>):</strong> <?= e($st['last_webhook_error']) ?></div>
    <?php endif; ?>
    <?php if (is_array($wh)): ?>
        <p class="small"><span class="status <?= !empty($wh['ok']) ? 'status-ok' : 'status-warn' ?>"><?= !empty($wh['ok']) ? 'Webhook verified in Whatomate' : 'Webhook needs attention' ?></span>
            <?= e($wh['message'] ?? '') ?> <span class="muted">(checked <?= e($local($st['webhook_check_at'])) ?>)</span></p>
    <?php endif; ?>

    <div class="wr-actions">
        <?php foreach ([['test', 'Test connection', 'Reads campaigns, contacts and webhooks once with the saved API key.'], ['webhook-check', 'Check webhook in Whatomate', 'Looks up this app\'s webhook URL in Whatomate: registered, active, events.'],
            ['webhook-test', 'Send test webhook', 'Asks Whatomate to send its signed test event to this app.'], ['sync', 'Sync now', 'Reads new data for up to 25 seconds.'], ['recalculate', 'Recalculate replies', 'Re-attributes every customer reply to campaigns.']] as [$act, $label, $help]): ?>
            <form method="post" action="<?= e($ctx->url('/watomate-report/connection/' . $o['id'] . '/' . $act)) ?>" data-busy>
                <?= $ctx->csrf->field() ?>
                <button type="submit" class="btn<?= $act === 'sync' ? ' btn-primary' : '' ?>" title="<?= e($help) ?>"<?= $o['api_key_last4'] === null && $act !== 'recalculate' ? ' disabled' : '' ?>><?= e($label) ?></button>
            </form>
        <?php endforeach; ?>
    </div>

    <div class="grid-2">
        <div>
            <h3 class="h4">Reused connection</h3>
            <dl class="deflist deflist-tight">
                <div><dt>Whatomate URL</dt><dd><code><?= e($whatomateUrl) ?></code> <span class="muted small">(NOTIFY_WHATOMATE_URL in .env)</span></dd></div>
                <div><dt>API key</dt><dd>••••<?= e($o['api_key_last4'] ?? '----') ?> <span class="muted small">encrypted; needs campaigns:read, contacts:read, chat:read (webhooks:read for the webhook check)</span></dd></div>
                <div><dt>Webhook URL</dt><dd><code class="break"><?= e($o['webhook_url']) ?></code> <button type="button" class="btn btn-small" data-copy-next>Copy</button><pre hidden><?= e($o['webhook_url']) ?></pre></dd></div>
                <div><dt>Webhook events</dt><dd><code>message.incoming</code> (required) · <code>message.outgoing</code> (recommended for instant business messages) · signing secret as set on the organization page</dd></div>
            </dl>
        </div>
        <form method="post" action="<?= e($ctx->url('/watomate-report/connection/' . $o['id'] . '/settings')) ?>" data-busy>
            <h3 class="h4">Report settings</h3>
            <?= $ctx->csrf->field() ?>
            <label class="checkbox"><input type="checkbox" name="enabled" value="1"<?= (int) $val('enabled') === 1 ? ' checked' : '' ?>> Collect data for this organization</label>
            <?php foreach ([
                'attribution_hours' => ['Attribution window (hours)', 'Customer messages up to this long after a campaign count as replies to it.'],
                'conversation_hours' => ['“Already chatting” window (hours)', 'A customer who wrote this long before a campaign is treated as already in a conversation (0 = off).'],
                'backfill_days' => ['History to read (days)', 'How far back message history is read from Whatomate.'],
                'text_retention_days' => ['Keep message text (days)', 'Older message text is erased; counts stay. 0 = keep.'],
            ] as $key => [$label, $hint]): ?>
                <div class="field">
                    <label for="<?= e($key . '-' . $o['id']) ?>"><?= e($label) ?></label>
                    <input type="number" id="<?= e($key . '-' . $o['id']) ?>" name="<?= e($key) ?>" value="<?= e($val($key)) ?>" min="<?= e(OrgState::LIMITS[$key][0]) ?>" max="<?= e(OrgState::LIMITS[$key][1]) ?>" required<?= isset($errs[$key]) ? ' aria-invalid="true"' : '' ?>>
                    <?php if (isset($errs[$key])): ?><p class="field-error"><?= e($errs[$key]) ?></p><?php endif; ?>
                    <span class="hint"><?= e($hint) ?></span>
                </div>
            <?php endforeach; ?>
            <label class="checkbox"><input type="checkbox" name="store_text" value="1"<?= (int) $val('store_text') === 1 ? ' checked' : '' ?>> Store message text (needed to read replies here; unticking erases stored text)</label>
            <button type="submit" class="btn">Save settings</button>
        </form>
    </div>

    <?php if ($o['runs'] !== []): ?>
        <details class="wr-runs">
            <summary>Recent syncs</summary>
            <div class="table-wrap"><table class="table table-compact">
                <thead><tr><th scope="col">Started</th><th scope="col">By</th><th scope="col">Result</th><th scope="col" class="num">API calls</th><th scope="col">Read</th></tr></thead>
                <tbody><?php foreach ($o['runs'] as $run): $d = json_decode((string) $run['detail_json'], true) ?: []; ?>
                    <tr><td data-label="Started" class="nowrap"><?= e($local($run['started_at'])) ?></td><td data-label="By"><?= e($run['trigger_by']) ?></td>
                        <td data-label="Result"><?= (int) $run['ok'] === 1 ? '<span class="status status-ok">OK</span>' : '<span class="status status-error">Error</span> ' . e((string) $run['error']) ?></td>
                        <td class="num" data-label="API calls"><?= e($run['api_calls']) ?></td>
                        <td data-label="Read"><?= e(sprintf('%d campaigns, %d recipients, %d contacts, %d messages', $d['campaigns'] ?? 0, $d['recipients'] ?? 0, $d['contacts'] ?? 0, $d['messages'] ?? 0)) ?><?= !empty($d['complete']) ? '' : ' <span class="muted">(continues next run)</span>' ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
        </details>
    <?php endif; ?>
</section>
<?php endforeach; ?>

<section class="panel" aria-labelledby="cron-h">
    <h2 id="cron-h" class="h3">Automatic sync (cron job)</h2>
    <p>Add this cron job in Hostinger hPanel → Advanced → Cron Jobs, <strong>every 5 minutes</strong>. It is separate from the mobile notification cron, which keeps running unchanged.</p>
    <pre class="wr-code">/usr/bin/php <?= e($root) ?>/bin/watomate-report.php sync</pre>
    <p class="muted small">Each run works for up to 45 seconds and continues where the previous one stopped, so the first full history import may take several runs.</p>
</section>

<details class="panel wr-defs">
    <summary>What Whatomate provides, and the limits</summary>
    <ul>
        <li><strong>Campaigns and recipients</strong> (sent, delivered, read, failed with times) come from Whatomate's API, including campaigns from before this report existed.</li>
        <li><strong>Message history</strong> is read per customer from Whatomate's API, back to the “History to read” limit. It is read in a way that does not mark chats as read for your agents.</li>
        <li><strong>Webhooks</strong> add customer messages (and business messages if “Message Outgoing” is ticked in Whatomate) the moment they happen. Whatomate does not send delivered/read status by webhook; those come from the sync.</li>
        <li>If Whatomate's <em>mask phone numbers</em> setting is on, campaign recipients are matched to customers through the message history instead of the phone number, which can take one more sync.</li>
        <li>Message templates' categories and Meta's own analytics are not part of this report.</li>
    </ul>
</details>
