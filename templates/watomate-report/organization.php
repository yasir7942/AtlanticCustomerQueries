<?php
use App\Support\Time;
use App\WatomateReport\Format;
use App\WatomateReport\ReportQuery;

/** @var \App\WatomateReport\Period $period @var \App\WatomateReport\ReportFilter $filter */
$tz = $ctx->timezone();
$q = $period->query() + $filter->query();
$s = $summary;
$kpi = fn (string $label, $value, $prev = null, string $kind = 'count', string $hint = ''): string => $view->partial('watomate-report/kpi', compact('label', 'value', 'prev', 'kind', 'hint'));
$customerLink = function (array $r) use ($ctx): string {
    $id = $r['contact_ref'] ?? null;
    $name = ($r['name'] ?? '') !== '' ? $r['name'] : (($r['phone'] ?? '') !== '' ? $r['phone'] : 'Customer');
    return $id ? '<a href="' . e($ctx->url('/watomate-report/customers/' . $id)) . '">' . e($name) . '</a>' : e($name);
};
$trendKeys = ['in' => 'Customer messages', 'out' => 'Business messages', 'repliers' => 'Customers who wrote'];
$newVsReturning = array_map(static fn (array $v): array => ['new' => $v['new'], 'returning' => max(0, $v['repliers'] - $v['new'])], $trend);
$actions = '<a class="btn" href="' . e($ctx->url('/watomate-report/organization/export', $q)) . '">Download CSV</a> <a class="btn" href="' . e($ctx->url('/watomate-report/organization/export', $q + ['format' => 'xlsx'])) . '">Download Excel</a>';
?>
<?= $view->partial('watomate-report/tabs', ['ctx' => $ctx, 'tab' => $tab, 'canManage' => $canManage, 'period' => $period, 'filter' => $filter, 'coverage' => $coverage,
    'heading' => 'Overall customer engagement', 'intro' => 'How customers interact with every WhatsApp message the organization sends, not only campaigns: who writes, how often, how quickly, and who is drifting away.', 'actions' => $actions]) ?>
<?= $view->partial('watomate-report/filters', ['ctx' => $ctx, 'period' => $period, 'filter' => $filter, 'action' => '/watomate-report/organization', 'orgs' => $orgs,
    'campaignOptions' => $campaignOptions, 'templateOptions' => $templateOptions, 'accountOptions' => $accountOptions, 'show' => ['account', 'granularity']]) ?>

<?php if (!empty($coverage['first_message_at'])): ?>
    <p class="muted small">Message history stored from <?= e(Time::local($coverage['first_message_at'], $tz, 'd M Y')) ?> (<?= e(number_format((int) $coverage['messages'])) ?> messages, <?= e(number_format((int) $coverage['contacts'])) ?> customers). “First-time” and “never replied” are judged on this stored history.</p>
<?php endif; ?>
<div class="wr-kpis">
    <?= $kpi('Unique customers contacted', $s['contacted'], $prev['contacted']) ?>
    <?= $kpi('Customer messages received', $s['inbound'], $prev['inbound']) ?>
    <?= $kpi('Unique customers who replied', $s['repliers'], $prev['repliers']) ?>
    <?= $kpi('Contacted, never replied', $s['never_replied'], null, 'count', 'No message from them in the stored history') ?>
    <?= $kpi('First-time customers', $s['first_time'], null, 'count', 'Wrote for the first time in this period') ?>
    <?= $kpi('Returning customers', $s['returning'], null, 'count', 'Had written before this period') ?>
    <?= $kpi('Repeat customers', $s['repeat'], null, 'count', 'Wrote on 2 or more days') ?>
    <?= $kpi('Open conversations now', $s['open_now'], null, 'count', 'Customer wrote in the last 24 h') ?>
</div>
<div class="wr-kpis">
    <?= $kpi('Average messages per customer', $s['avg_replies'], null, 'decimal') ?>
    <?= $kpi('Average response time', $s['avg_response'], null, 'minutes', $s['response_samples'] > 0 ? 'Business message → next customer message' : '') ?>
    <?= $kpi('Contacted, no reply this period', $s['no_reply_in_period']) ?>
    <?= $kpi('Business messages sent', $s['outbound'], $prev['outbound']) ?>
</div>

<section class="panel">
    <?= $view->partial('watomate-report/chart-lines', ['id' => 'trend', 'title' => 'Customer engagement over time (' . ['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly'][$filter->granularity] . ')', 'series' => $trend, 'keys' => $trendKeys, 'note' => $tz]) ?>
</section>
<div class="grid-2">
    <section class="panel">
        <?= $view->partial('watomate-report/chart-lines', ['id' => 'newret', 'title' => 'New vs returning engaged customers', 'series' => $newVsReturning, 'keys' => ['new' => 'New (first message ever)', 'returning' => 'Returning']]) ?>
    </section>
    <section class="panel">
        <?= $view->partial('watomate-report/chart-columns', ['id' => 'org-resp', 'title' => 'Customer response time distribution', 'labels' => ReportQuery::RESPONSE_BUCKETS, 'values' => $responseTimes['buckets'],
            'note' => $responseTimes['count'] > 0 ? 'Average ' . Format::duration($responseTimes['average']) . ' · ' . number_format($responseTimes['count']) . ' replies' : '']) ?>
    </section>
</div>

<div class="grid-2">
    <section class="panel" aria-labelledby="engaged-h">
        <h2 id="engaged-h" class="h3">Most engaged customers</h2>
        <?php if ($mostEngaged === []): ?><p class="muted">No customer messages in this period.</p><?php else: ?>
        <div class="table-wrap"><table class="table table-compact">
            <thead><tr><th scope="col">Customer</th><th scope="col" class="num">Messages</th><th scope="col" class="num">Active days</th><th scope="col">Last message</th></tr></thead>
            <tbody><?php foreach ($mostEngaged as $r): ?>
                <tr><td data-label="Customer"><?= $customerLink($r) ?><span class="sub"><bdi><?= e($r['phone'] ?? '') ?></bdi><?= count($orgs) > 1 ? ' · ' . e($r['org_name']) : '' ?></span></td>
                    <td class="num" data-label="Messages"><?= e(number_format((int) $r['inbound'])) ?></td><td class="num" data-label="Active days"><?= e($r['active_days']) ?></td>
                    <td data-label="Last message" class="nowrap"><?= e(Time::local($r['last_at'], $tz, 'd M, H:i')) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
    </section>
    <section class="panel" aria-labelledby="decl-h">
        <h2 id="decl-h" class="h3">Declining engagement</h2>
        <p class="muted small">Wrote in the previous period (<?= e($period->prevLabel()) ?>) but not in this one.</p>
        <?php if ($declining === []): ?><p class="muted">Nobody stopped writing.</p><?php else: ?>
        <div class="table-wrap"><table class="table table-compact">
            <thead><tr><th scope="col">Customer</th><th scope="col" class="num">Messages before</th><th scope="col">Last message</th></tr></thead>
            <tbody><?php foreach ($declining as $r): ?>
                <tr><td data-label="Customer"><?= $customerLink($r) ?><span class="sub"><bdi><?= e($r['phone'] ?? '') ?></bdi></span></td>
                    <td class="num" data-label="Messages before"><?= e(number_format((int) $r['prev_inbound'])) ?></td>
                    <td data-label="Last message" class="nowrap"><?= e(Time::local($r['last_at'], $tz, 'd M, H:i')) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
    </section>
</div>

<div class="grid-2">
    <?= $view->partial('watomate-report/chart-bars', ['id' => 'by-campaign', 'title' => 'Engagement by campaign', 'note' => 'Customers who replied', 'color' => 's1',
        'rows' => array_map(static fn (array $c): array => ['label' => $c['name'], 'value' => $c['recipients_synced_at'] === null ? null : (int) $c['repliers'],
            'display' => $c['recipients_synced_at'] === null ? '—' : number_format((int) $c['repliers']) . ' · ' . Format::pct($c['response_rate']), 'href' => $ctx->url('/watomate-report/campaigns/' . $c['id'])], $byCampaign)]) ?>
    <?= $view->partial('watomate-report/chart-bars', ['id' => 'by-template', 'title' => 'Engagement by message template', 'note' => 'Response rate', 'color' => 's3', 'max' => 1.0,
        'rows' => array_map(static fn (array $t): array => ['label' => $t['template_name'] !== '' ? $t['template_name'] : '(no template name)', 'value' => $t['response_rate'],
            'display' => Format::pct($t['response_rate']) . ' · ' . Format::num($t['repliers']) . ' customers', 'sub' => $t['campaigns'] . ' campaign(s)'], $byTemplate)]) ?>
</div>

<section class="panel" aria-labelledby="by-org">
    <h2 id="by-org" class="h3">Engagement by organization</h2>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th scope="col">Organization</th><th scope="col" class="num">Business messages</th><th scope="col" class="num">Customer messages</th>
            <th scope="col" class="num">Customers contacted</th><th scope="col" class="num">Customers who wrote</th><th scope="col" class="num">Campaigns</th>
            <th scope="col" class="num">Campaign response rate</th></tr></thead>
        <tbody><?php foreach ($byOrg as $o): ?>
            <tr><td data-label="Organization"><?= e($o['org_name']) ?></td><td class="num" data-label="Business messages"><?= e(number_format($o['outbound'])) ?></td>
                <td class="num" data-label="Customer messages"><?= e(number_format($o['inbound'])) ?></td><td class="num" data-label="Customers contacted"><?= e(number_format($o['contacted'])) ?></td>
                <td class="num" data-label="Customers who wrote"><?= e(number_format($o['repliers'])) ?></td><td class="num" data-label="Campaigns"><?= e(number_format((int) ($o['campaigns'] ?? 0))) ?></td>
                <td class="num" data-label="Campaign response rate"><?= e(Format::pct($o['response_rate'] ?? null)) ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
</section>
