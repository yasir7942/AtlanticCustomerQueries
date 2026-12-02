<?php
/** @var callable $at */
$manage = $ctx->can('notifications.manage');
$help = [
    'InvalidCredentials' => 'The Firebase (FCM v1) key uploaded to Expo is missing or wrong. Upload the service-account key again with eas credentials.',
    'MismatchSenderId' => 'The app was built with a different Firebase project than the key uploaded to Expo.',
    'UNAUTHORIZED' => 'NOTIFY_EXPO_ACCESS_TOKEN is wrong or revoked, or Expo push security requires one.',
    'InvalidProviderToken' => 'The Apple push key uploaded to Expo is invalid.',
];
?>
<div class="page-head">
    <div>
        <h1>Push credential issues</h1>
        <p class="page-sub muted">Problems that affect every phone (wrong keys or access tokens), shown separately from individual phone errors.</p>
    </div>
</div>
<?= $view->partial('notifications/tabs', ['ctx' => $ctx, 'problems' => $problems]) ?>

<?php if (!$open): ?>
    <div class="alert alert-success" role="status">No open issues. Expo has not reported a credential problem.</div>
<?php else: ?>
<div class="table-wrap">
    <table class="table">
        <thead><tr><th scope="col">Problem</th><th scope="col">Where</th><th scope="col" class="num">Times</th><th scope="col">First seen</th><th scope="col">Last seen</th><?php if ($manage): ?><th scope="col"><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($open as $i): ?>
            <tr>
                <td data-label="Problem"><code><?= e($i['code']) ?></code><span class="sub"><?= e($help[$i['code']] ?? ($i['detail'] ?? '')) ?></span></td>
                <td data-label="Where" class="mono small"><?= e($i['scope']) ?></td>
                <td data-label="Times" class="num"><?= e((int) $i['occurrences']) ?></td>
                <td data-label="First seen"><?= e($at($i['first_seen_at'])) ?></td>
                <td data-label="Last seen"><?= e($at($i['last_seen_at'])) ?></td>
                <?php if ($manage): ?>
                    <td data-label="Actions"><form method="post" action="<?= e($ctx->url('/notifications/issues/resolve')) ?>" class="inline-form">
                        <?= $ctx->csrf->field() ?>
                        <input type="hidden" name="code" value="<?= e($i['code']) ?>"><input type="hidden" name="scope" value="<?= e($i['scope']) ?>">
                        <button type="submit" class="btn btn-small">Mark as fixed</button>
                    </form></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php if ($resolved): ?>
    <h2 class="h3">Recently fixed</h2>
    <ul class="plain-list">
        <?php foreach ($resolved as $i): ?><li><code><?= e($i['code']) ?></code> <span class="muted small"><?= e($i['scope']) ?> · fixed <?= e($at($i['resolved_at'])) ?></span></li><?php endforeach; ?>
    </ul>
<?php endif; ?>
