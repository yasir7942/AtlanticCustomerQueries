<?php
/** @var callable $at */
$manage = $ctx->can('notifications.manage');
$reasons = [
    'logout' => 'Signed out', 'token_moved' => 'App reinstalled', 'device_not_registered' => 'App removed or token expired',
    'admin' => 'Stopped by a Developer',
];
?>
<div class="page-head">
    <div>
        <h1>Registered phones</h1>
        <p class="page-sub muted"><?= e(number_format($counts['active'])) ?> active phone(s) for <?= e(number_format($counts['users'])) ?> staff member(s). A phone registers itself when its user signs in to Atlantic Chat and allows notifications.</p>
    </div>
</div>
<?= $view->partial('notifications/tabs', ['ctx' => $ctx, 'problems' => $problems]) ?>

<form method="get" action="<?= e($ctx->url('/notifications/devices')) ?>" class="filters">
    <div class="field">
        <label for="q">Search</label>
        <input id="q" name="q" value="<?= e($q) ?>" placeholder="Name, email or device">
    </div>
    <div class="field">
        <label for="filter">Show</label>
        <select id="filter" name="filter">
            <?php foreach (['active' => 'Active', 'inactive' => 'Inactive', 'all' => 'All'] as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $filter === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="filters-actions"><button type="submit" class="btn">Apply</button></div>
</form>

<?php if (!$rows): ?>
    <div class="empty"><h2 class="h3">No phones</h2><p>Phones appear here after staff sign in to the Atlantic Chat app.</p></div>
<?php else: ?>
<div class="table-wrap">
    <table class="table">
        <thead><tr>
            <th scope="col">Staff member (Whatomate)</th><th scope="col">Phone</th><th scope="col">App</th><th scope="col">Status</th><th scope="col">Registered</th>
            <?php if ($manage): ?><th scope="col"><span class="visually-hidden">Actions</span></th><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $d): ?>
            <tr>
                <td data-label="Staff member"><strong><?= e($d['whatomate_user_name'] ?: 'Unknown name') ?></strong><span class="sub"><?= e($d['whatomate_user_email'] ?: $d['whatomate_user_id']) ?></span></td>
                <td data-label="Phone"><?= e($d['device_label'] ?: ucfirst((string) $d['platform'])) ?><span class="sub mono"><?= e($d['installation_id']) ?></span></td>
                <td data-label="App"><?= e($d['app_version'] ?: '?') ?> · <?= e($d['app_environment']) ?><?= (int) $d['preview_enabled'] === 1 ? '' : '<span class="sub">Previews hidden</span>' ?></td>
                <td data-label="Status"><?= (int) $d['active'] === 1 ? '<span class="status status-ok">Receiving</span>' : '<span class="status status-warn">' . e($reasons[$d['deactivated_reason']] ?? ($d['deactivated_reason'] ?: 'Inactive')) . '</span>' ?></td>
                <td data-label="Registered"><?= e($at($d['last_registered_at'])) ?></td>
                <?php if ($manage): ?>
                    <td data-label="Actions" class="nowrap">
                        <?php if ((int) $d['active'] === 1 && in_array(strtolower($d['installation_id']), $testable, true)): ?>
                            <form method="post" action="<?= e($ctx->url('/notifications/devices/' . $d['id'] . '/test')) ?>" class="inline-form">
                                <?= $ctx->csrf->field() ?><button type="submit" class="btn btn-small">Send test alert</button>
                            </form>
                        <?php endif; ?>
                        <?php if ((int) $d['active'] === 1): ?>
                            <form method="post" action="<?= e($ctx->url('/notifications/devices/' . $d['id'] . '/deactivate')) ?>" class="inline-form" data-confirm="Stop alerts to this phone?">
                                <?= $ctx->csrf->field() ?><button type="submit" class="btn btn-small btn-ghost">Stop alerts</button>
                            </form>
                        <?php else: ?>
                            <?php if ($d['deactivated_reason'] === 'admin'): ?>
                                <form method="post" action="<?= e($ctx->url('/notifications/devices/' . $d['id'] . '/resume')) ?>" class="inline-form">
                                    <?= $ctx->csrf->field() ?><button type="submit" class="btn btn-small">Resume alerts</button>
                                </form>
                            <?php endif; ?>
                            <form method="post" action="<?= e($ctx->url('/notifications/devices/' . $d['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete this phone? It registers again when its user next opens Atlantic Chat.">
                                <?= $ctx->csrf->field() ?><button type="submit" class="btn btn-small btn-ghost">Delete</button>
                            </form>
                        <?php endif; ?>
                    </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?= $view->partial('partials/pagination', ['ctx' => $ctx, 'page' => $page, 'pages' => $pages, 'path' => '/notifications/devices', 'query' => ['filter' => $filter, 'q' => $q]]) ?>
<?php if ($manage && !$testable): ?>
    <p class="small muted">To send test alerts, list a phone's installation ID (shown in the app under Settings) in <code>NOTIFY_TEST_PUSH_ALLOWED_INSTALLATIONS</code> in the server's <code>.env</code>.</p>
<?php endif; ?>
<?php endif; ?>
