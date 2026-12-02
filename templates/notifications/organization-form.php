<?php
/** Shared fields for adding and editing an organization. @var array $errors @var callable $v @var callable $invalid @var string $accountsText */
?>
<div class="field">
    <label for="name">Name in alerts <span class="hint">e.g. UAE Sales. Alerts read "UAE Sales · Customer name"</span></label>
    <input id="name" name="name" required maxlength="60" value="<?= e($v('name')) ?>"<?= $invalid('name') ?>>
    <?= $view->partial('partials/field-error', ['errors' => $errors, 'name' => 'name']) ?>
</div>
<div class="field">
    <label for="preview">Alert content</label>
    <select id="preview" name="preview"<?= $invalid('preview') ?>>
        <option value="allow"<?= $v('preview', 'allow') === 'allow' ? ' selected' : '' ?>>Show sender and message text</option>
        <option value="never"<?= $v('preview') === 'never' ? ' selected' : '' ?>>Hide: "New message in Atlantic Chat" only</option>
    </select>
    <p class="hint">Staff can also hide previews on their own phone in the app's settings.</p>
    <?= $view->partial('partials/field-error', ['errors' => $errors, 'name' => 'preview']) ?>
</div>
<div class="field">
    <label for="mask_phone_numbers">Customer phone numbers in alerts</label>
    <select id="mask_phone_numbers" name="mask_phone_numbers"<?= $invalid('mask_phone_numbers') ?>>
        <option value="auto"<?= $v('mask_phone_numbers', 'auto') === 'auto' ? ' selected' : '' ?>>Same as Whatomate's "mask phone numbers" setting</option>
        <option value="yes"<?= $v('mask_phone_numbers') === 'yes' ? ' selected' : '' ?>>Always mask (••••••0001)</option>
        <option value="no"<?= $v('mask_phone_numbers') === 'no' ? ' selected' : '' ?>>Never mask</option>
    </select>
    <?= $view->partial('partials/field-error', ['errors' => $errors, 'name' => 'mask_phone_numbers']) ?>
</div>
<div class="field field-full">
    <label for="whatsapp_accounts">Only these WhatsApp accounts <span class="hint">optional, one account name per line; leave empty to alert for every account in the organization</span></label>
    <textarea id="whatsapp_accounts" name="whatsapp_accounts" rows="3" maxlength="2000"<?= $invalid('whatsapp_accounts') ?>><?= e($accountsText) ?></textarea>
    <?= $view->partial('partials/field-error', ['errors' => $errors, 'name' => 'whatsapp_accounts']) ?>
</div>
