<div class="page-head">
    <div>
        <h1>Mobile app notification setup</h1>
        <p class="page-sub muted">What the server needs so Atlantic Chat phones get an alert for every new WhatsApp message.</p>
    </div>
</div>
<?= $view->partial('notifications/tabs', ['ctx' => $ctx, 'problems' => $problems]) ?>

<section class="panel" aria-labelledby="env-h">
    <h2 id="env-h" class="h3">1. Server settings (<code>.env</code>)</h2>
    <p class="small">Values live only in the server's <code>.env</code> file, never in the database or this page. Secret values are not shown.</p>
    <div class="table-wrap">
        <table class="table table-compact">
            <thead><tr><th scope="col">Setting</th><th scope="col">Status</th><th scope="col">Value</th></tr></thead>
            <tbody>
            <?php foreach ($checks as [$name, $ok, $value]): ?>
                <tr>
                    <td data-label="Setting"><code><?= e($name) ?></code></td>
                    <td data-label="Status"><?= $ok ? '<span class="status status-ok">OK</span>' : '<span class="status status-warn">Missing</span>' ?></td>
                    <td data-label="Value" class="break"><?= e($value) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr>
                <td data-label="Setting">Database tables</td>
                <td data-label="Status"><?= $migrated ? '<span class="status status-ok">OK</span>' : '<span class="status status-warn">Missing</span>' ?></td>
                <td data-label="Value"><?= $migrated ? 'notify_* tables exist' : 'Run php bin/migrate.php, or import database/notifications-mysql.sql in phpMyAdmin' ?></td>
            </tr>
            </tbody>
        </table>
    </div>
</section>

<section class="panel" aria-labelledby="cron-h">
    <h2 id="cron-h" class="h3">2. Cron job (every minute)</h2>
    <p class="small">Alerts are sent immediately when Whatomate calls the webhook. The cron job retries temporary failures, checks delivery receipts and erases old message previews. In Hostinger: hPanel → Advanced → Cron Jobs → Custom, every minute (<code>* * * * *</code>):</p>
    <div class="code-block"><button type="button" class="btn btn-small copy-btn" data-copy-next>Copy</button><pre><code><?= e($cronCommand) ?></code></pre></div>
    <p class="small muted">Replace the path with the real folder on the server if it differs (for example <code>/home/u123456789/domains/order.atlantichealthline.com/inquiry-app/bin/notifications.php</code>).</p>
</section>

<section class="panel" aria-labelledby="org-h">
    <h2 id="org-h" class="h3">3. Connect each Whatomate organization</h2>
    <ol class="small">
        <li>In Whatomate, as an Admin of the organization: <strong>Settings → API Keys</strong> → create a key (it starts with <code>whm_</code>).</li>
        <li>Here: <a href="<?= e($ctx->url('/notifications/organizations/new')) ?>">Organizations → Add organization</a>. Paste the organization ID and the API key.</li>
        <li>Copy the webhook URL and signing secret shown once, then in Whatomate: <strong>Settings → Webhooks → Add</strong>, event <strong>message.incoming</strong>, paste both, save, and press <strong>Test</strong>. The organization page shows "Receiving" when the test arrives.</li>
        <li>Staff who should get every alert need a Whatomate role with <code>chat:read</code> and <code>contacts:read</code>. Agents without <code>contacts:read</code> are alerted only for chats assigned to them.</li>
    </ol>
</section>

<section class="panel" aria-labelledby="app-h">
    <h2 id="app-h" class="h3">4. Mobile app build settings</h2>
    <p class="small">The app (folder <code>mobile-app</code>) must point at this server. In <code>mobile-app/.env</code> or <code>eas.json</code>:</p>
    <div class="code-block"><button type="button" class="btn btn-small copy-btn" data-copy-next>Copy</button><pre><code>EXPO_PUBLIC_NOTIFY_URL=<?= e($apiUrl) ?></code></pre></div>
    <p class="small">The app's EAS project ID must also be listed in <code>NOTIFY_EXPO_ALLOWED_PROJECT_IDS</code> above.</p>
</section>
