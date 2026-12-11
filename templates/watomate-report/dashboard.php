<?php
use App\WatomateReport\Format;
use App\WatomateReport\ReportQuery;

/** @var \App\WatomateReport\Period $period @var \App\WatomateReport\ReportFilter $filter */
$s = $summary;
$q = $period->query() + $filter->query();
$kpi = fn (string $label, $value, $prev = null, string $kind = 'count', string $hint = ''): string => $view->partial('watomate-report/kpi', compact('label', 'value', 'prev', 'kind', 'hint'));
$sent = $s['sent_ok'] ?? null;
?>
<?= $view->partial('watomate-report/tabs', ['ctx' => $ctx, 'tab' => $tab, 'canManage' => $canManage, 'period' => $period, 'filter' => $filter, 'coverage' => $coverage,
    'heading' => 'Watomate Report', 'intro' => 'Organization-wide WhatsApp campaign and engagement statistics from Whatomate, compared with the previous period (' . $period->prevLabel() . ').']) ?>
<?= $view->partial('watomate-report/filters', ['ctx' => $ctx, 'period' => $period, 'filter' => $filter, 'action' => '/watomate-report', 'orgs' => $orgs,
    'campaignOptions' => $campaignOptions, 'templateOptions' => $templateOptions, 'accountOptions' => $accountOptions]) ?>

<h2 class="h3 wr-section">Campaigns</h2>
<div class="wr-kpis">
    <?= $kpi('Total campaigns', $s['campaigns'], $prev['campaigns']) ?>
    <?= $kpi('Messages sent', $s['sent'], $prev['sent'], 'count', number_format((int) $s['recipients']) . ' recipients') ?>
    <?= $kpi('Delivered', $s['delivered'], $prev['delivered']) ?>
    <?= $kpi('Read', $s['read_n'], $prev['read_n']) ?>
    <?= $kpi('Failed', $s['failed'], $prev['failed']) ?>
    <?= $kpi('Customer replies', $s['replies'], $prev['replies'], 'count', 'Attributed to campaigns') ?>
    <?= $kpi('Unique customers replied', $s['repliers'], $prev['repliers']) ?>
    <?= $kpi('Customers who did not respond', $s['non_responders'], $prev['non_responders']) ?>
</div>
<div class="wr-kpis">
    <?= $kpi('Response rate', $s['response_rate'], $prev['response_rate'], 'pct', 'Replied sends ÷ successful sends') ?>
    <?= $kpi('Delivery rate', $s['delivery_rate'], $prev['delivery_rate'], 'pct', 'Delivered ÷ sent') ?>
    <?= $kpi('Read rate', $s['read_rate'], $prev['read_rate'], 'pct', 'Read ÷ delivered') ?>
    <?= $kpi('Campaign engagement rate', $s['engagement_rate'], $prev['engagement_rate'], 'pct', 'Read or replied ÷ successful sends') ?>
    <?= $kpi('Average time to first reply', $s['avg_response'], $prev['avg_response'], 'minutes') ?>
    <?= $kpi('Ongoing conversations', $s['ongoing'], $prev['ongoing'], 'count', 'Customer kept chatting after a reply') ?>
    <?= $kpi('Replied several times', $s['multiple'], $prev['multiple']) ?>
    <?= $kpi('Already chatting (not counted)', $s['existing'], $prev['existing'], 'count', 'Replies in a conversation started before the campaign') ?>
</div>

<h2 class="h3 wr-section">All WhatsApp messages</h2>
<div class="wr-kpis">
    <?= $kpi('Business messages sent', $messages['outbound'], $prevMessages['outbound'], 'count', 'Campaigns, agents and automations') ?>
    <?= $kpi('Customer messages received', $messages['inbound'], $prevMessages['inbound']) ?>
    <?= $kpi('Unique customers contacted', $messages['contacted'], $prevMessages['contacted']) ?>
    <?= $kpi('Unique customers who wrote', $messages['repliers'], $prevMessages['repliers']) ?>
</div>

<section class="panel">
    <?= $view->partial('watomate-report/chart-lines', ['id' => 'inout', 'title' => 'Daily inbound vs outbound messages', 'series' => $inOut,
        'keys' => ['out' => 'Business → customer', 'in' => 'Customer → business'], 'note' => $ctx->timezone()]) ?>
</section>
<div class="grid-2">
    <section class="panel">
        <?= $view->partial('watomate-report/chart-lines', ['id' => 'delivery', 'title' => 'Campaign delivery and read trend', 'series' => $activity,
            'keys' => ['sent' => 'Sent', 'delivered' => 'Delivered', 'read' => 'Read', 'replied' => 'First replies'], 'note' => 'By the time each status happened']) ?>
    </section>
    <section class="panel">
        <?= $view->partial('watomate-report/chart-columns', ['id' => 'resp', 'title' => 'Time to first reply after a campaign', 'labels' => ReportQuery::RESPONSE_BUCKETS,
            'values' => $responseTimes['buckets'], 'note' => $responseTimes['count'] > 0 ? 'Average ' . Format::duration($responseTimes['average']) . ' · ' . number_format($responseTimes['count']) . ' replies' : '']) ?>
    </section>
</div>
<div class="grid-2">
    <?= $view->partial('watomate-report/chart-bars', ['id' => 'top-replies', 'title' => 'Campaigns with the most customer replies', 'color' => 's1',
        'rows' => array_map(static fn (array $c): array => ['label' => $c['name'], 'value' => $c['recipients_synced_at'] === null ? null : (int) $c['replies'],
            'display' => $c['recipients_synced_at'] === null ? '—' : number_format((int) $c['replies']) . ' · ' . Format::pct($c['response_rate']),
            'sub' => \App\Support\Time::local($c['campaign_date'], $ctx->timezone(), 'd M'), 'href' => $ctx->url('/watomate-report/campaigns/' . $c['id'])],
            array_values(array_filter($topCampaigns, static fn (array $c): bool => (int) ($c['replies'] ?? 0) > 0)))]) ?>
    <?= $view->partial('watomate-report/chart-bars', ['id' => 'templates', 'title' => 'Most effective templates', 'note' => 'By response rate', 'color' => 's3', 'max' => 1.0,
        'rows' => array_map(static fn (array $t): array => ['label' => $t['template_name'] !== '' ? $t['template_name'] : '(no template name)', 'value' => $t['response_rate'],
            'display' => Format::pct($t['response_rate']), 'sub' => $t['campaigns'] . ' campaign(s)',
            'tip' => sprintf('%s: response %s, read %s, %s sent', $t['template_name'], Format::pct($t['response_rate']), Format::pct($t['read_rate']), Format::num($t['sent']))],
            $templates)]) ?>
</div>

<details class="panel wr-defs">
    <summary>How these numbers are calculated</summary>
    <ul>
        <li><strong>Sent, delivered, read, failed</strong> are Whatomate's own campaign counters. Campaigns are counted on their start date.</li>
        <li><strong>Customer replies</strong> are messages from the customer after a campaign reached them: either a reply to the campaign message itself (quote or button), or their first messages within the attribution window (a Developer setting, default 72 hours), and never past the next campaign sent to the same customer.</li>
        <li>Customers who had already written in the hours before the campaign are shown as <strong>already chatting</strong> and are not counted as campaign responses, so ongoing support chats do not inflate campaign results.</li>
        <li><strong>Response rate</strong> = sends with a campaign reply ÷ successful sends. <strong>Engagement rate</strong> = sends that were read or replied to ÷ successful sends.</li>
        <li><strong>All WhatsApp messages</strong> covers every message stored from Whatomate's message history and webhooks for the period, not only campaigns.</li>
        <li>“—” means the data is not available (for example, a campaign whose recipients have not been read yet); it is never used for zero.</li>
    </ul>
</details>
