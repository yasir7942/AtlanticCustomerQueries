<?php
/** Header and sub-menu shared by every Watomate Report page. @var string $tab @var bool $canManage */
$tabs = [
    ['/watomate-report', 'Dashboard', 'dashboard'],
    ['/watomate-report/campaigns', 'Campaigns', 'campaigns'],
    ['/watomate-report/engagement', 'Customer engagement', 'engagement'],
    ['/watomate-report/organization', 'Organization engagement', 'organization'],
];
if ($canManage) {
    $tabs[] = ['/watomate-report/connection', 'Connection & API', 'connection'];
}
$keep = isset($period, $filter) ? $period->query() + array_intersect_key($filter->query(), array_flip(['org'])) : [];
?>
<div class="page-head">
    <div>
        <p class="crumb muted">Watomate Report</p>
        <h1><?= e($heading ?? 'Watomate Report') ?></h1>
        <p class="muted page-sub"><?= e($intro ?? 'WhatsApp campaign performance and customer engagement from Whatomate: who responds, how often, how quickly, and which campaigns create conversations.') ?></p>
    </div>
    <?php if (!empty($actions)): ?><div class="head-actions"><?= $actions ?></div><?php endif; ?>
</div>
<nav class="subnav" aria-label="Watomate Report">
    <ul>
        <?php foreach ($tabs as [$href, $label, $key]): ?>
            <li><a href="<?= e($ctx->url($href, $key === 'connection' ? [] : $keep)) ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a></li>
        <?php endforeach; ?>
    </ul>
</nav>
<?php if (isset($coverage) && $tab !== 'connection'): ?>
    <?php if (($coverage['campaigns'] ?? 0) == 0 && ($coverage['messages'] ?? 0) == 0): ?>
        <div class="alert alert-info" role="status">
            <strong>No Whatomate data has been collected yet.</strong>
            The numbers below show “—” or 0 until the first sync.
            <?php if ($canManage): ?><a href="<?= e($ctx->url('/watomate-report/connection')) ?>">Open Connection &amp; API</a> to test the connection and run a sync.<?php else: ?>Ask a Developer to run the first sync.<?php endif; ?>
        </div>
    <?php elseif (($coverage['campaigns_pending'] ?? 0) > 0 || ($coverage['unlinked'] ?? 0) > 0): ?>
        <p class="muted small wr-note">
            <?php if (($coverage['campaigns_pending'] ?? 0) > 0): ?>Reply data is still being collected for <?= e($coverage['campaigns_pending']) ?> campaign(s) (shown as “—”). <?php endif; ?>
            <?php if (($coverage['unlinked'] ?? 0) > 0): ?><?= e(number_format((int) $coverage['unlinked'])) ?> successful send(s) are not yet matched to a Whatomate contact, so replies to them cannot be counted yet. <?php endif; ?>
            <?php if (!empty($coverage['last_sync_at'])): ?>Last sync <?= e(\App\Support\Time::local($coverage['last_sync_at'], $ctx->timezone())) ?>.<?php endif; ?>
        </p>
    <?php endif; ?>
<?php endif; ?>
