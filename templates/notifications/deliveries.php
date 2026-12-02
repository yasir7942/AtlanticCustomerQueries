<?php
/** @var callable $at */
$eventStates = ['pending' => 'Waiting', 'fanned_out' => 'Processed', 'expired' => 'Too old', 'ignored' => 'Ignored', 'failed' => 'Could not check recipients'];
?>
<div class="page-head">
    <div>
        <h1>Alert deliveries</h1>
        <p class="page-sub muted">One row per incoming WhatsApp message. Message text is never shown here and previews are erased after a few hours.</p>
    </div>
</div>
<?= $view->partial('notifications/tabs', ['ctx' => $ctx, 'problems' => $problems]) ?>

<form method="get" action="<?= e($ctx->url('/notifications/deliveries')) ?>" class="filters">
    <div class="field">
        <label for="org">Organization</label>
        <select id="org" name="org">
            <option value="">All</option>
            <?php foreach ($orgs as $o): ?><option value="<?= e($o['id']) ?>"<?= (string) $org === (string) $o['id'] ? ' selected' : '' ?>><?= e($o['name']) ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="state">Status</label>
        <select id="state" name="state">
            <option value="">All</option>
            <?php foreach ($eventStates as $k => $label): ?><option value="<?= e($k) ?>"<?= $state === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="filters-actions"><button type="submit" class="btn">Apply</button></div>
</form>

<?php if (!$rows): ?>
    <div class="empty"><h2 class="h3">No messages yet</h2><p>Rows appear when Whatomate sends a message.incoming webhook.</p></div>
<?php else: ?>
<div class="table-wrap">
    <table class="table">
        <thead><tr>
            <th scope="col">Received</th><th scope="col">Organization</th><th scope="col">Status</th>
            <th scope="col" class="num">Phones</th><th scope="col" class="num">Sent</th><th scope="col" class="num">Waiting</th><th scope="col" class="num">Failed</th><th scope="col" class="num">Not sent</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td data-label="Received"><a href="<?= e($ctx->url('/notifications/deliveries/' . $r['id'])) ?>"><?= e($at($r['received_at'])) ?></a><span class="sub"><?= e($r['message_type'] ?: 'text') ?> · <?= e($r['whatsapp_account']) ?></span></td>
                <td data-label="Organization"><?= e($r['org_name']) ?></td>
                <td data-label="Status"><?= e($eventStates[$r['state']] ?? $r['state']) ?><?= $r['last_error'] ? '<span class="sub">' . e($r['last_error']) . '</span>' : '' ?></td>
                <td data-label="Phones" class="num"><?= e((int) $r['n_total']) ?></td>
                <td data-label="Sent" class="num"><?= e((int) $r['n_accepted']) ?></td>
                <td data-label="Waiting" class="num"><?= e((int) $r['n_waiting']) ?></td>
                <td data-label="Failed" class="num"><?= e((int) $r['n_failed'] + (int) $r['n_unknown']) ?></td>
                <td data-label="Not sent" class="num"><?= e((int) $r['n_suppressed']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?= $view->partial('partials/pagination', ['ctx' => $ctx, 'page' => $page, 'pages' => $pages, 'path' => '/notifications/deliveries', 'query' => ['org' => $org, 'state' => $state]]) ?>
<?php endif; ?>
