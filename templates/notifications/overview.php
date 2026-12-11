<?php
/** @var callable $at @var callable $ago @var array $stateLabels */
$sent = ($last24['accepted_expo'] ?? 0) + ($last24['accepted_platform'] ?? 0);
$failed = ($last24['failed'] ?? 0) + ($last24['unknown'] ?? 0);
$manage = $ctx->can('notifications.manage');
$cronOk = $cronAge !== null && $cronAge < 300;
?>
<div class="page-head">
    <div>
        <h1>Mobile App Notification</h1>
        <p class="page-sub muted">Every setting and configuration on these pages is for the Atlantic Chat mobile app's notifications only: push alerts to staff phones for new WhatsApp messages in Whatomate. Staff sign in to the app with their Whatomate account. Ecommerce order messages are managed under WhatsApp Ecommerce.</p>
    </div>
    <?php if ($manage): ?><a class="btn btn-primary" href="<?= e($ctx->url('/notifications/organizations/new')) ?>">Add organization</a><?php endif; ?>
</div>
<?= $view->partial('notifications/tabs', ['ctx' => $ctx, 'problems' => $problems]) ?>

<?php if ($issues): ?>
    <div class="alert alert-error" role="alert">
        <strong>Push credentials need attention.</strong> Expo reported <?= e(count($issues)) ?> account-level problem(s), so alerts are failing for every phone.
        <a href="<?= e($ctx->url('/notifications/issues')) ?>">See the issues</a>
    </div>
<?php endif; ?>
<?php if (!$cronOk): ?>
    <div class="alert alert-warning" role="status">
        <strong>The notification cron job <?= $cronAge === null ? 'has never run' : 'last ran ' . e($ago($cronAge)) ?>.</strong>
        Alerts are still sent right after each message, but retries, delivery receipts and clean-up need the cron job running every minute.
        <a href="<?= e($ctx->url('/notifications/setup')) ?>">How to set it up</a>
    </div>
<?php endif; ?>

<div class="kpis">
    <div class="kpi"><div class="kpi-body"><span class="kpi-label">Messages in the last 24 h</span><span class="kpi-value"><?= e(number_format($events24)) ?></span></div></div>
    <div class="kpi"><div class="kpi-body"><span class="kpi-label">Alerts sent (24 h)</span><span class="kpi-value"><?= e(number_format($sent)) ?></span></div></div>
    <div class="kpi"><div class="kpi-body"><span class="kpi-label">Failed or unknown (24 h)</span><span class="kpi-value"><?= e(number_format($failed)) ?></span></div></div>
    <div class="kpi"><div class="kpi-body"><span class="kpi-label">Phones receiving alerts</span><span class="kpi-value"><?= e(number_format($devices['active'])) ?></span><span class="sub"><?= e(number_format($devices['users'])) ?> staff</span></div></div>
</div>

<div class="grid-2">
    <section class="panel" aria-labelledby="org-h">
        <h2 id="org-h" class="h3">Organizations</h2>
        <?php if (!$orgs): ?>
            <p class="muted">No Whatomate organization is connected yet.<?= $manage ? ' Add one to get its webhook URL.' : '' ?></p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table table-compact">
                    <thead><tr><th scope="col">Organization</th><th scope="col">Last message</th><th scope="col">Webhook</th></tr></thead>
                    <tbody>
                    <?php foreach ($orgs as $o): ?>
                        <tr>
                            <td data-label="Organization"><a href="<?= e($ctx->url('/notifications/organizations/' . $o['id'])) ?>"><?= e($o['name']) ?></a>
                                <?php if ($o['status'] !== 'active'): ?><span class="status status-warn">Inactive</span><?php endif; ?>
                                <?php if ($o['api_key_last4'] === null): ?><span class="status status-warn">No API key</span><?php endif; ?></td>
                            <td data-label="Last message"><?= $o['last_event_at'] ? e($ago($now - (int) $o['last_event_at'])) : '<span class="muted">None yet</span>' ?></td>
                            <td data-label="Webhook">
                                <?php if ($o['last_rejected_at'] && (int) $o['last_rejected_at'] > (int) $o['last_event_at']): ?>
                                    <span class="status status-warn">Rejected <?= e($ago($now - (int) $o['last_rejected_at'])) ?> (<?= e($o['last_rejected_reason']) ?>)</span>
                                <?php elseif ($o['last_event_at'] || $o['last_test_at']): ?>
                                    <span class="status status-ok">Receiving</span>
                                <?php else: ?>
                                    <span class="muted">Waiting for first webhook</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="panel" aria-labelledby="queue-h">
        <h2 id="queue-h" class="h3">Delivery status</h2>
        <dl class="deflist deflist-tight">
            <div><dt>Cron job</dt><dd><?= $cronOk ? '<span class="status status-ok">Running</span> ' . e($ago($cronAge)) : '<span class="status status-warn">' . e($cronAge === null ? 'Never ran' : 'Last ran ' . $ago($cronAge)) . '</span>' ?></dd></div>
            <div><dt>Oldest waiting alert</dt><dd><?= $backlog === 0 ? 'None waiting' : e($ago($backlog)) ?></dd></div>
            <div><dt>Push credentials</dt><dd><?= $issues ? '<span class="status status-warn">Attention required</span>' : '<span class="status status-ok">OK</span>' ?></dd></div>
        </dl>
        <h3 class="h4">Last 24 hours</h3>
        <?php if (!$last24): ?>
            <p class="muted">No alerts in the last 24 hours.</p>
        <?php else: ?>
            <ul class="plain-list">
                <?php foreach ($last24 as $state => $count): ?>
                    <li><?= e($stateLabels[$state] ?? $state) ?>: <strong><?= e(number_format($count)) ?></strong></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($errors24): ?>
            <h3 class="h4">Errors</h3>
            <ul class="plain-list">
                <?php foreach (array_slice($errors24, 0, 8, true) as $code => $count): ?><li><code><?= e($code) ?></code> × <?= e($count) ?></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <p class="small"><a href="<?= e($ctx->url('/notifications/deliveries')) ?>">All deliveries</a></p>
    </section>
</div>
