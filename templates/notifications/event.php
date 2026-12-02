<?php
/** @var callable $at @var array $stateLabels */
$explain = [
    'expired' => 'The alert was too old to be useful by the time it could be sent.',
    'device_inactive' => 'The phone signed out before the alert was sent.',
    'device_rebound' => 'Someone else signed in on that phone before the alert was sent.',
    'not_eligible' => 'The staff member no longer had access to this chat in Whatomate.',
    'eligibility_unverified' => 'Whatomate could not be reached to confirm who may see the chat.',
    'project_not_allowed' => 'The phone runs an app build that is not allowed on this server.',
    'organization_not_configured' => 'The organization was deactivated.',
    'DeviceNotRegistered' => 'The app was removed from the phone or its push token expired.',
];
?>
<div class="page-head">
    <div>
        <p class="crumb"><a href="<?= e($ctx->url('/notifications/deliveries')) ?>">← Deliveries</a></p>
        <h1>Alert for message received <?= e($at($event['received_at'])) ?></h1>
        <p class="muted"><?= e($event['org_name']) ?> · <?= e($event['whatsapp_account']) ?> · <?= e($event['message_type'] ?: 'text') ?> · contact <code><?= e($event['contact_id']) ?></code></p>
    </div>
</div>
<?= $view->partial('notifications/tabs', ['ctx' => $ctx, 'problems' => $problems]) ?>
<?php if ($event['last_error']): ?><div class="alert alert-warning" role="status"><?= e($event['last_error']) ?></div><?php endif; ?>

<?php if (!$deliveries): ?>
    <div class="empty"><h2 class="h3">No phones were alerted</h2>
        <p><?= $event['state'] === 'pending' ? 'This message is still being processed.' : 'Nobody with access to this chat had a registered phone, or the alert could not be sent.' ?></p></div>
<?php else: ?>
<div class="table-wrap">
    <table class="table">
        <thead><tr><th scope="col">Staff member</th><th scope="col">Phone</th><th scope="col">Result</th><th scope="col" class="num">Attempts</th><th scope="col">Sent</th></tr></thead>
        <tbody>
        <?php foreach ($deliveries as $d): ?>
            <tr>
                <td data-label="Staff member"><?= e($d['whatomate_user_name'] ?: $d['whatomate_user_id']) ?><span class="sub"><?= e($d['whatomate_user_email']) ?></span></td>
                <td data-label="Phone"><?= e($d['device_label'] ?: ucfirst((string) $d['platform'])) ?></td>
                <td data-label="Result"><?= e($stateLabels[$d['state']] ?? $d['state']) ?>
                    <?php if ($d['error_code']): ?><span class="sub"><code><?= e($d['error_code']) ?></code> <?= e($explain[$d['error_code']] ?? '') ?></span><?php endif; ?></td>
                <td data-label="Attempts" class="num"><?= e((int) $d['attempts']) ?></td>
                <td data-label="Sent"><?= e($at($d['sent_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<p class="small muted">"Delivered to Google/Apple" means the platform accepted the alert; it does not prove the person saw it.</p>
<?php endif; ?>
