<?php
use App\Support\Time;
use App\WatomateReport\Format;

/** @var array $contact @var list<array> $sends @var list<array> $messages */
$tz = $ctx->timezone();
$c = $contact;
$name = $c['name'] !== '' ? $c['name'] : ($c['phone'] !== '' ? $c['phone'] : 'Customer');
?>
<div class="page-head">
    <div>
        <p class="crumb"><a href="<?= e($ctx->url('/watomate-report/engagement')) ?>">← Customer engagement</a></p>
        <h1><bdi><?= e($name) ?></bdi></h1>
        <p class="muted page-sub"><bdi><?= e($c['phone']) ?></bdi> · <?= e($c['org_name']) ?><?= $c['whatsapp_account'] !== '' ? ' · ' . e($c['whatsapp_account']) : '' ?></p>
    </div>
    <form method="post" action="<?= e($ctx->url('/watomate-report/customers/' . $c['id'] . '/refresh')) ?>" data-busy class="head-actions">
        <?= $ctx->csrf->field() ?>
        <button type="submit" class="btn">Refresh from Whatomate</button>
    </form>
</div>
<div class="wr-kpis">
    <?= $view->partial('watomate-report/kpi', ['label' => 'Messages stored', 'value' => (int) $c['messages']]) ?>
    <?= $view->partial('watomate-report/kpi', ['label' => 'Messages from the customer', 'value' => (int) $c['inbound']]) ?>
    <?= $view->partial('watomate-report/kpi', ['label' => 'Campaigns received', 'value' => count($sends)]) ?>
    <?= $view->partial('watomate-report/kpi', ['label' => 'Campaigns replied to', 'value' => count(array_filter($sends, static fn (array $s): bool => in_array($s['engagement'], ['Replied once', 'Replied several times', 'Ongoing conversation'], true)))]) ?>
</div>
<dl class="deflist deflist-tight panel">
    <div><dt>Last message</dt><dd><?= e($c['last_message_at'] ? Time::local($c['last_message_at'], $tz) : '—') ?></dd></div>
    <div><dt>Last message from the customer</dt><dd><?= e($c['last_inbound_at'] ? Time::local($c['last_inbound_at'], $tz) : '—') ?></dd></div>
    <div><dt>History stored since</dt><dd><?= e($c['first_message_at'] ? Time::local($c['first_message_at'], $tz) : '—') ?></dd></div>
    <div><dt>History last read from Whatomate</dt><dd><?= e($c['messages_synced_at'] ? Time::local($c['messages_synced_at'], $tz) : 'not yet') ?></dd></div>
</dl>

<section class="panel" aria-labelledby="sends-h">
    <h2 id="sends-h" class="h3">Campaigns sent to this customer</h2>
    <?php if ($sends === []): ?><p class="muted">No campaign sends are linked to this customer.</p><?php else: ?>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th scope="col">Campaign</th><th scope="col">Sent</th><th scope="col">Status</th><th scope="col">Engagement</th><th scope="col" class="num">Replies</th><th scope="col">First reply</th><th scope="col">Response time</th></tr></thead>
        <tbody><?php foreach ($sends as $s): ?>
            <tr><td data-label="Campaign"><a href="<?= e($ctx->url('/watomate-report/campaigns/' . $s['campaign_ref'])) ?>"><?= e($s['campaign_name']) ?></a><span class="sub"><?= e($s['template_name']) ?></span></td>
                <td data-label="Sent" class="nowrap"><?= e($s['sent_at'] ? Time::local($s['sent_at'], $tz) : '—') ?></td>
                <td data-label="Status"><?= e($s['status']) ?></td>
                <td data-label="Engagement"><span class="status <?= e(Format::engagementClass($s['engagement'])) ?>"><?= e($s['engagement']) ?></span><?php if ($s['reply_source']): ?><span class="sub"><?= e(Format::source($s['reply_source'])) ?></span><?php endif; ?></td>
                <td class="num" data-label="Replies"><?= e((int) $s['reply_count']) ?></td>
                <td data-label="First reply" class="nowrap"><?= e($s['first_reply_at'] ? Time::local($s['first_reply_at'], $tz) : '—') ?></td>
                <td data-label="Response time"><?= e(Format::duration($s['response_seconds'])) ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</section>

<section class="panel" aria-labelledby="conv-h">
    <div class="panel-head">
        <h2 id="conv-h" class="h3">WhatsApp conversation</h2>
        <span class="muted small"><?= e(number_format($total)) ?> stored message(s), newest first</span>
    </div>
    <?php if ($messages === []): ?>
        <p class="muted">No messages stored yet. Use “Refresh from Whatomate” to read this customer's history.</p>
    <?php else: ?>
        <ol class="wr-conversation">
            <?php foreach ($messages as $m): $in = $m['direction'] === 'incoming'; ?>
                <li class="wr-msg <?= $in ? 'wr-msg-in' : 'wr-msg-out' ?>">
                    <div class="wr-msg-meta">
                        <strong><?= $in ? 'Customer' : 'Business' ?></strong>
                        · <time datetime="<?= e(Time::iso($m['created_at'])) ?>"><?= e(Time::local($m['created_at'], $tz)) ?></time>
                        <?php if ($m['message_type'] !== '' && $m['message_type'] !== 'text'): ?> · <?= e($m['message_type']) ?><?php endif; ?>
                        <?php if (!$in && $m['status'] !== ''): ?> · <?= e($m['status']) ?><?php endif; ?>
                        <?php if ($m['campaign_name']): ?> · <span class="tag">Campaign: <a href="<?= e($ctx->url('/watomate-report/campaigns/' . $m['campaign_ref'])) ?>"><?= e($m['campaign_name']) ?></a></span><?php endif; ?>
                        <?php if ($m['reply_to_message_id']): ?> · <span class="muted">reply to an earlier message</span><?php endif; ?>
                    </div>
                    <div class="wr-msg-text"><?= $m['content'] !== null && $m['content'] !== '' ? nl2br(e($m['content'])) : '<span class="muted">' . ($m['message_type'] !== '' && $m['message_type'] !== 'text' ? '[' . e($m['message_type']) . ']' : '(text not stored)') . '</span>' ?></div>
                </li>
            <?php endforeach; ?>
        </ol>
        <?= $view->partial('partials/pagination', ['page' => $page, 'pages' => $pages, 'path' => '/watomate-report/customers/' . $c['id'], 'query' => [], 'ctx' => $ctx]) ?>
    <?php endif; ?>
</section>
