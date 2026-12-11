<?php
/** Sub-menu shared by every Mobile App Notification page. */
$p = $ctx->request->path;
$tabs = [
    ['/notifications', 'Overview', $p === '/notifications'],
    ['/notifications/organizations', 'Organizations', str_starts_with($p, '/notifications/organizations')],
    ['/notifications/devices', 'Phones', str_starts_with($p, '/notifications/devices')],
    ['/notifications/deliveries', 'Deliveries', str_starts_with($p, '/notifications/deliveries')],
    ['/notifications/issues', 'Issues', str_starts_with($p, '/notifications/issues')],
    ['/notifications/setup', 'Setup', $p === '/notifications/setup'],
];
?>
<nav class="subnav" aria-label="Mobile App Notification">
    <ul>
        <?php foreach ($tabs as [$href, $label, $active]): ?>
            <li><a href="<?= e($ctx->url($href)) ?>"<?= $active ? ' aria-current="page"' : '' ?>><?= e($label) ?></a></li>
        <?php endforeach; ?>
    </ul>
</nav>
<?php if (!empty($problems)): ?>
    <div class="alert alert-warning" role="status">
        <strong>Mobile notifications are not fully configured.</strong>
        Phones cannot register and no alerts are sent until this is fixed in the server's <code>.env</code> file:
        <ul>
            <?php foreach ($problems as $problem): ?><li><?= e($problem) ?></li><?php endforeach; ?>
        </ul>
        <a href="<?= e($ctx->url('/notifications/setup')) ?>">Open the setup checklist</a>
    </div>
<?php endif; ?>
