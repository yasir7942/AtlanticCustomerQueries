<?php /** @var bool $configured @var bool $canManage */ ?>
<div class="page-head">
    <div>
        <p class="crumb muted">Watomate Report</p>
        <h1>Watomate Report</h1>
        <p class="muted page-sub">WhatsApp campaign and customer engagement analytics from Whatomate.</p>
    </div>
</div>
<div class="empty">
    <h2 class="h3">One-time setup needed</h2>
    <p>The report's database tables have not been created yet.</p>
    <?php if ($canManage): ?>
        <p>Run the SQL in <code>database/migrations/005_watomate_report.sql</code> on the database (phpMyAdmin → SQL), or <code>php bin/migrate.php</code>, then reload this page.</p>
        <?php if (!$configured): ?><p>The Whatomate connection (NOTIFY_* settings) also needs to be configured: <a href="<?= e($ctx->url('/notifications/setup')) ?>">open the setup checklist</a>.</p><?php endif; ?>
    <?php else: ?>
        <p>Ask a Developer to finish the setup.</p>
    <?php endif; ?>
</div>
