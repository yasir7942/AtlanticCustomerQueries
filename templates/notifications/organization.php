<?php
/** @var callable $at */
$manage = $ctx->can('notifications.manage');
$v = fn (string $k, mixed $d = '') => $old[$k] ?? $org[$k] ?? $d;
$invalid = fn (string $k) => !empty($errors[$k]) ? ' aria-invalid="true" aria-describedby="' . e($k) . '-error"' : '';
[$checkType, $checkMessage] = $check !== null ? array_pad(explode('|', $check, 2), 2, '') : [null, null];
?>
<div class="page-head">
    <div>
        <p class="crumb"><a href="<?= e($ctx->url('/notifications/organizations')) ?>">← Organizations</a></p>
        <h1><?= e($org['name']) ?> <span class="status <?= $org['status'] === 'active' ? 'status-ok' : 'status-warn' ?>"><?= e(ucfirst($org['status'])) ?></span></h1>
        <p class="muted">Whatomate organization <code><?= e($org['whatomate_org_id']) ?></code> · <?= e(number_format($stats['events24'])) ?> messages in 24 h · <a href="<?= e($ctx->url('/notifications/deliveries', ['org' => $org['id']])) ?>">deliveries</a></p>
    </div>
</div>
<?= $view->partial('notifications/tabs', ['ctx' => $ctx, 'problems' => $problems]) ?>
<?php if ($errors): ?><div class="alert alert-error" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
<?php if ($checkType !== null): ?>
    <div class="alert <?= $checkType === 'ok' ? 'alert-success' : 'alert-error' ?>" role="status"><?= e($checkMessage) ?></div>
<?php endif; ?>

<?php if ($secret !== null): ?>
    <section class="secret-box" role="alert" aria-labelledby="secret-h">
        <h2 id="secret-h" class="h3">Copy the signing secret now</h2>
        <p>This is the only time it is shown. In Whatomate: <strong>Settings → Webhooks</strong>, add (or edit) the webhook for event <strong>message.incoming</strong>, paste the URL and this secret, save, then press <strong>Test</strong>.</p>
        <div class="copy-row">
            <input type="text" readonly value="<?= e($secret) ?>" id="webhook-secret" class="mono" aria-label="Webhook signing secret" data-select-on-focus>
            <button type="button" class="btn btn-primary" data-copy="#webhook-secret">Copy secret</button>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="hook-h">
    <h2 id="hook-h" class="h3">Webhook for Whatomate</h2>
    <dl class="deflist deflist-tight">
        <div><dt>URL</dt><dd class="copy-row"><code id="webhook-url" class="break"><?= e($webhookUrl) ?></code> <button type="button" class="btn btn-small" data-copy="#webhook-url">Copy</button></dd></div>
        <div><dt>Event</dt><dd><code>message.incoming</code></dd></div>
        <div><dt>Signing secret</dt><dd><?= $org['rotation_until'] ? 'Rotated; the previous secret still works until ' . e($at($org['rotation_until'])) : 'Set (shown only when created or rotated)' ?></dd></div>
        <div><dt>Last test</dt><dd><?= $org['last_test_at'] ? e($at($org['last_test_at'])) : '<span class="muted">Never</span>' ?></dd></div>
        <div><dt>Last message</dt><dd><?= $org['last_event_at'] ? e($at($org['last_event_at'])) : '<span class="muted">Never</span>' ?></dd></div>
        <div><dt>Last rejected</dt><dd><?= $org['last_rejected_at'] ? e($at($org['last_rejected_at'])) . ' (' . e($org['last_rejected_reason']) . ')' : '<span class="muted">Never</span>' ?></dd></div>
    </dl>
    <?php if ($manage): ?>
        <form method="post" action="<?= e($ctx->url('/notifications/organizations/' . $org['id'] . '/rotate-secret')) ?>" class="inline-form" data-confirm="Create a new signing secret? You must paste it into Whatomate.">
            <?= $ctx->csrf->field() ?>
            <label class="checkbox small"><input type="checkbox" name="immediate" value="1"> Stop the old secret immediately (if it leaked)</label>
            <button type="submit" class="btn">Create new signing secret</button>
        </form>
    <?php endif; ?>
</section>

<div class="grid-2">
    <section class="panel" aria-labelledby="key-h">
        <h2 id="key-h" class="h3">Whatomate API key</h2>
        <p class="small">Lets this server read the organization's members and roles to decide who gets each alert. Create it in Whatomate as an Admin of this organization.</p>
        <p><?= $org['has_api_key'] ? 'Saved, ending <code>' . e($org['api_key_last4']) . '</code>' : '<span class="status status-warn">Missing: no alerts can be sent</span>' ?></p>
        <?php if ($manage): ?>
            <form method="post" action="<?= e($ctx->url('/notifications/organizations/' . $org['id'] . '/check')) ?>" class="inline-form">
                <?= $ctx->csrf->field() ?>
                <button type="submit" class="btn"<?= $org['has_api_key'] ? '' : ' disabled' ?>>Check connection</button>
            </form>
            <hr>
            <form method="post" action="<?= e($ctx->url('/notifications/organizations/' . $org['id'] . '/api-key')) ?>" class="stack" data-busy>
                <?= $ctx->csrf->field() ?>
                <div class="field">
                    <label for="api_key"><?= $org['has_api_key'] ? 'Replace API key' : 'Add API key' ?></label>
                    <input id="api_key" name="api_key" type="password" required maxlength="64" autocomplete="off" spellcheck="false" class="mono">
                </div>
                <button type="submit" class="btn">Save API key</button>
            </form>
        <?php endif; ?>
    </section>

    <section class="panel" aria-labelledby="set-h">
        <h2 id="set-h" class="h3">Alert settings</h2>
        <?php if ($manage): ?>
            <form method="post" action="<?= e($ctx->url('/notifications/organizations/' . $org['id'])) ?>" class="stack" data-busy>
                <?= $ctx->csrf->field() ?>
                <?= $view->partial('notifications/organization-form', ['errors' => $errors, 'v' => $v, 'invalid' => $invalid, 'accountsText' => implode("\n", (array) ($old['whatsapp_accounts'] ?? $org['whatsapp_accounts_list']))]) ?>
                <button type="submit" class="btn">Save settings</button>
            </form>
        <?php else: ?>
            <dl class="deflist deflist-tight">
                <div><dt>Alert content</dt><dd><?= $org['preview'] === 'allow' ? 'Sender and message text' : 'Hidden' ?></dd></div>
                <div><dt>Phone masking</dt><dd><?= e(['auto' => 'Same as Whatomate', 'yes' => 'Always', 'no' => 'Never'][$org['mask_phone_numbers']] ?? $org['mask_phone_numbers']) ?></dd></div>
                <div><dt>WhatsApp accounts</dt><dd><?= $org['whatsapp_accounts_list'] ? e(implode(', ', $org['whatsapp_accounts_list'])) : 'All' ?></dd></div>
            </dl>
        <?php endif; ?>
    </section>
</div>

<?php if ($manage): ?>
<section class="panel danger-zone" aria-labelledby="life-h">
    <h2 id="life-h" class="h3">Status</h2>
    <form method="post" action="<?= e($ctx->url('/notifications/organizations/' . $org['id'] . '/status')) ?>" class="stack">
        <?= $ctx->csrf->field() ?>
        <?php if ($org['status'] === 'active'): ?>
            <input type="hidden" name="status" value="inactive">
            <p class="small">Deactivating rejects this organization's webhooks, so no alerts are sent for it. History and settings are kept.</p>
            <button type="submit" class="btn btn-danger">Deactivate organization</button>
        <?php else: ?>
            <input type="hidden" name="status" value="active">
            <button type="submit" class="btn">Activate organization</button>
        <?php endif; ?>
    </form>
</section>
<?php endif; ?>
