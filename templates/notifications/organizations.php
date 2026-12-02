<?php
/** @var callable $at */
$manage = $ctx->can('notifications.manage');
?>
<div class="page-head">
    <div>
        <h1>Whatomate organizations</h1>
        <p class="page-sub muted">Each organization has its own webhook URL and signing secret, because Whatomate's webhook does not say which organization it came from.</p>
    </div>
    <?php if ($manage): ?><a class="btn btn-primary" href="<?= e($ctx->url('/notifications/organizations/new')) ?>">Add organization</a><?php endif; ?>
</div>
<?= $view->partial('notifications/tabs', ['ctx' => $ctx, 'problems' => $problems]) ?>

<?php if (!$orgs): ?>
    <div class="empty">
        <h2 class="h3">No organizations yet</h2>
        <p><?= $manage ? 'Add a Whatomate organization to get its webhook URL.' : 'A Developer connects Whatomate organizations. They will appear here.' ?></p>
    </div>
<?php else: ?>
<div class="table-wrap">
    <table class="table">
        <thead><tr>
            <th scope="col">Name in alerts</th><th scope="col">Status</th><th scope="col">API key</th><th scope="col">Previews</th>
            <th scope="col" class="num">Messages (24 h)</th><th scope="col">Last message</th>
        </tr></thead>
        <tbody>
        <?php foreach ($orgs as $o): ?>
            <tr>
                <td data-label="Name"><a href="<?= e($ctx->url('/notifications/organizations/' . $o['id'])) ?>"><strong><?= e($o['name']) ?></strong></a><span class="sub mono"><?= e($o['whatomate_org_id']) ?></span></td>
                <td data-label="Status"><span class="status <?= $o['status'] === 'active' ? 'status-ok' : 'status-warn' ?>"><?= e(ucfirst($o['status'])) ?></span></td>
                <td data-label="API key"><?= $o['has_api_key'] ? '…' . e($o['api_key_last4']) : '<span class="status status-warn">Missing</span>' ?></td>
                <td data-label="Previews"><?= $o['preview'] === 'allow' ? 'Sender and text' : 'Hidden' ?></td>
                <td data-label="Messages (24 h)" class="num"><?= e(number_format($counts[(int) $o['id']] ?? 0)) ?></td>
                <td data-label="Last message"><?= $o['last_event_at'] ? e($at($o['last_event_at'])) : '<span class="muted">Never</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
