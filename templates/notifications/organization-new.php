<?php
$v = fn (string $k, mixed $d = '') => $old[$k] ?? $d;
$invalid = fn (string $k) => !empty($errors[$k]) ? ' aria-invalid="true" aria-describedby="' . e($k) . '-error"' : '';
?>
<div class="page-head">
    <div>
        <p class="crumb"><a href="<?= e($ctx->url('/notifications/organizations')) ?>">← Organizations</a></p>
        <h1>Add Whatomate organization</h1>
    </div>
</div>
<?= $view->partial('notifications/tabs', ['ctx' => $ctx, 'problems' => $problems]) ?>
<?php if ($errors): ?><div class="alert alert-error" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
<form method="post" action="<?= e($ctx->url('/notifications/organizations')) ?>" class="panel form-grid" data-busy>
    <?= $ctx->csrf->field() ?>
    <div class="field">
        <label for="whatomate_org_id">Whatomate organization ID <span class="hint">Whatomate → Settings → Organization (a UUID)</span></label>
        <input id="whatomate_org_id" name="whatomate_org_id" required maxlength="36" value="<?= e($v('whatomate_org_id')) ?>" autocapitalize="off" spellcheck="false" class="mono"<?= $invalid('whatomate_org_id') ?>>
        <?= $view->partial('partials/field-error', ['errors' => $errors, 'name' => 'whatomate_org_id']) ?>
    </div>
    <div class="field">
        <label for="api_key">Whatomate API key <span class="hint">created by an Admin of this organization; starts with whm_</span></label>
        <input id="api_key" name="api_key" type="password" maxlength="64" autocomplete="off" spellcheck="false" class="mono"<?= $invalid('api_key') ?>>
        <p class="hint">Used only by this server to read who belongs to the organization. Stored encrypted; never sent to phones. You can add it later.</p>
        <?= $view->partial('partials/field-error', ['errors' => $errors, 'name' => 'api_key']) ?>
    </div>
    <?= $view->partial('notifications/organization-form', ['errors' => $errors, 'v' => $v, 'invalid' => $invalid, 'accountsText' => implode("\n", (array) ($old['whatsapp_accounts'] ?? []))]) ?>
    <div class="form-actions field-full">
        <button type="submit" class="btn btn-primary">Add organization</button>
        <a class="btn btn-ghost" href="<?= e($ctx->url('/notifications/organizations')) ?>">Cancel</a>
    </div>
</form>
