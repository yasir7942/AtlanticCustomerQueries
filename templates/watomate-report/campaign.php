<?php
use App\Support\Time;
use App\WatomateReport\Format;
use App\WatomateReport\ReportFilter;
use App\WatomateReport\ReportQuery;

/** @var array $campaign @var ReportFilter $filter */
$tz = $ctx->timezone();
$c = $campaign;
$synced = $c['recipients_synced_at'] !== null;
$base = '/watomate-report/campaigns/' . $c['id'];
$q = array_filter(['q' => $filter->q, 'engagement' => $filter->engagement]);
$kpi = fn (string $label, $value, string $kind = 'count', string $hint = ''): string => $view->partial('watomate-report/kpi', compact('label', 'value', 'kind', 'hint'));
$actions = '<a class="btn" href="' . e($ctx->url($base . '/export', $q)) . '">Download CSV</a> <a class="btn" href="' . e($ctx->url($base . '/export', $q + ['format' => 'xlsx'])) . '">Download Excel</a>';
?>
<div class="page-head">
    <div>
        <p class="crumb"><a href="<?= e($ctx->url('/watomate-report/campaigns')) ?>">← Campaign reports</a></p>
        <h1><?= e($c['name']) ?> <span class="status <?= $c['status'] === 'completed' ? 'status-ok' : 'status-warn' ?>"><?= e($c['status']) ?></span></h1>
        <p class="muted page-sub">
            Campaign ID <span class="mono"><?= e($c['campaign_id']) ?></span> · <?= e($c['org_name']) ?><?= $c['whatsapp_account'] !== '' ? ' · ' . e($c['whatsapp_account']) : '' ?>
            · Template <strong><?= e($c['template_name'] !== '' ? $c['template_name'] : '—') ?></strong>
            · <?= e(Time::local($c['campaign_date'], $tz)) ?><?= $c['completed_at'] ? ' → ' . e(Time::local($c['completed_at'], $tz)) : '' ?>
        </p>
    </div>
    <div class="head-actions"><?= $actions ?></div>
</div>
<?php if (!$synced): ?>
    <div class="alert alert-info" role="status">The recipients of this campaign have not been read from Whatomate yet, so reply statistics are not available (—). They appear after the next sync.</div>
<?php endif; ?>
<div class="wr-kpis">
    <?= $kpi('Total recipients', (int) $c['total_recipients']) ?>
    <?= $kpi('Messages sent', (int) $c['sent_count']) ?>
    <?= $kpi('Delivered', (int) $c['delivered_count']) ?>
    <?= $kpi('Read', (int) $c['read_count']) ?>
    <?= $kpi('Failed', (int) $c['failed_count']) ?>
    <?= $kpi('Total replies', $synced ? (int) $c['replies'] : null) ?>
    <?= $kpi('Unique customers replied', $synced ? (int) $c['repliers'] : null) ?>
    <?= $kpi('Customers who did not reply', $synced ? $c['non_responders'] : null) ?>
</div>
<div class="wr-kpis">
    <?= $kpi('Response rate', $c['response_rate'], 'pct') ?>
    <?= $kpi('Delivery rate', $c['delivery_rate'], 'pct') ?>
    <?= $kpi('Read rate', $c['read_rate'], 'pct') ?>
    <?= $kpi('Engagement rate', $c['engagement_rate'], 'pct') ?>
    <?= $kpi('Average time to first reply', $synced ? $c['avg_response'] : null, 'minutes') ?>
    <?= $kpi('Replied several times', $synced ? (int) $c['multiple'] : null) ?>
    <?= $kpi('Ongoing conversations', $synced ? (int) $c['ongoing'] : null) ?>
    <?= $kpi('Already chatting (not counted)', $synced ? (int) $c['existing'] : null) ?>
</div>
<div class="grid-2">
    <section class="panel">
        <?= $view->partial('watomate-report/chart-columns', ['id' => 'c-resp', 'title' => 'Response time distribution', 'labels' => ReportQuery::RESPONSE_BUCKETS, 'values' => $responseTimes['buckets'],
            'note' => $responseTimes['count'] > 0 ? 'Average ' . Format::duration($responseTimes['average']) : '']) ?>
    </section>
    <?= $view->partial('watomate-report/chart-bars', ['id' => 'c-funnel', 'title' => 'From send to conversation', 'color' => 's2',
        'rows' => [
            ['label' => 'Sent', 'value' => (int) $c['sent_count'], 'display' => number_format((int) $c['sent_count'])],
            ['label' => 'Delivered', 'value' => (int) $c['delivered_count'], 'display' => number_format((int) $c['delivered_count']) . ' · ' . Format::pct($c['delivery_rate'])],
            ['label' => 'Read', 'value' => (int) $c['read_count'], 'display' => number_format((int) $c['read_count']) . ' · ' . Format::pct($c['read_rate'])],
            ['label' => 'Replied', 'value' => $synced ? (int) $c['replied_sends'] : null, 'display' => $synced ? number_format((int) $c['replied_sends']) . ' · ' . Format::pct($c['response_rate']) : '—'],
            ['label' => 'Ongoing conversation', 'value' => $synced ? (int) $c['ongoing'] : null, 'display' => $synced ? number_format((int) $c['ongoing']) : '—'],
        ]]) ?>
</div>

<h2 class="h3 wr-section">Customers</h2>
<form method="get" action="<?= e($ctx->url($base)) ?>" class="toolbar" aria-label="Customer filters">
    <div class="field field-inline">
        <label for="engagement">Engagement</label>
        <select id="engagement" name="engagement">
            <option value="">All recipients</option>
            <?php foreach (ReportFilter::ENGAGEMENT as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $filter->engagement === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field field-inline">
        <label for="q">Customer</label>
        <input type="search" id="q" name="q" value="<?= e($filter->q) ?>" placeholder="Name or number" maxlength="100">
    </div>
    <button type="submit" class="btn">Apply</button>
    <p class="toolbar-note"><?= e(number_format($total)) ?> recipient(s)</p>
</form>
<?= $view->partial('watomate-report/engagement-table', ['ctx' => $ctx, 'rows' => $rows, 'showCampaign' => false]) ?>
<?= $view->partial('partials/pagination', ['page' => $page, 'pages' => $pages, 'path' => $base, 'query' => $q, 'ctx' => $ctx]) ?>
