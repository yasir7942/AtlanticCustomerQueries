<?php
use App\Support\Time;
use App\WatomateReport\Format;

/** @var \App\WatomateReport\Period $period @var \App\WatomateReport\ReportFilter $filter */
$tz = $ctx->timezone();
$q = $period->query() + $filter->query();
$sortLink = fn (string $key, string $label): string => '<a href="' . e($ctx->url('/watomate-report/campaigns', $q + ['sort' => $key])) . '"' . ($sort === $key ? ' aria-current="true" class="wr-sorted"' : '') . '>' . e($label) . '</a>';
$actions = '<a class="btn" href="' . e($ctx->url('/watomate-report/campaigns/export', $q)) . '">Download CSV</a> <a class="btn" href="' . e($ctx->url('/watomate-report/campaigns/export', $q + ['format' => 'xlsx'])) . '">Download Excel</a>';
?>
<?= $view->partial('watomate-report/tabs', ['ctx' => $ctx, 'tab' => $tab, 'canManage' => $canManage, 'period' => $period, 'filter' => $filter, 'coverage' => $coverage,
    'heading' => 'Campaign reports', 'intro' => 'Every WhatsApp campaign with delivery, read and reply statistics. Open a campaign for its customer-level report.', 'actions' => $actions]) ?>
<?= $view->partial('watomate-report/filters', ['ctx' => $ctx, 'period' => $period, 'filter' => $filter, 'action' => '/watomate-report/campaigns', 'orgs' => $orgs,
    'campaignOptions' => $campaignOptions, 'templateOptions' => $templateOptions, 'accountOptions' => $accountOptions, 'show' => ['template', 'account']]) ?>

<?php if ($comparison !== []): ?>
<div class="grid-2">
    <?= $view->partial('watomate-report/chart-bars', ['id' => 'cmp-response', 'title' => 'Campaign-wise response rate', 'note' => 'Latest ' . count($comparison) . ' campaigns', 'color' => 's1', 'max' => 1.0,
        'rows' => array_map(static fn (array $c): array => ['label' => $c['name'], 'value' => $c['response_rate'], 'display' => Format::pct($c['response_rate']),
            'sub' => Time::local($c['campaign_date'], $tz, 'd M'), 'href' => $ctx->url('/watomate-report/campaigns/' . $c['id'])], $comparison)]) ?>
    <?= $view->partial('watomate-report/chart-bars', ['id' => 'cmp-read', 'title' => 'Campaign performance: read rate', 'note' => 'Read ÷ delivered', 'color' => 's2', 'max' => 1.0,
        'rows' => array_map(static fn (array $c): array => ['label' => $c['name'], 'value' => $c['read_rate'], 'display' => Format::pct($c['read_rate']) . ' read · ' . Format::pct($c['delivery_rate']) . ' delivered',
            'sub' => Time::local($c['campaign_date'], $tz, 'd M'), 'href' => $ctx->url('/watomate-report/campaigns/' . $c['id'])], $comparison)]) ?>
</div>
<?php endif; ?>

<?php if ($rows === []): ?>
    <div class="empty">
        <h2 class="h3">No campaigns in this period</h2>
        <p>Campaigns appear here after they are started in Whatomate and the report has synced.</p>
    </div>
<?php else: ?>
<p class="muted small"><?= e(number_format($total)) ?> campaign(s) · sort by <?= $sortLink('date', 'date') ?> · <?= $sortLink('name', 'name') ?> · <?= $sortLink('recipients', 'recipients') ?> · <?= $sortLink('replies', 'replies') ?> · <?= $sortLink('response', 'response rate') ?> · <?= $sortLink('read', 'read rate') ?></p>
<div class="table-wrap">
    <table class="table table-compact wr-table">
        <thead><tr>
            <th scope="col">Campaign</th><th scope="col">Template</th><th scope="col">Date</th>
            <th scope="col" class="num">Recipients</th><th scope="col" class="num">Sent</th><th scope="col" class="num">Delivered</th><th scope="col" class="num">Read</th><th scope="col" class="num">Failed</th>
            <th scope="col" class="num">Replies</th><th scope="col" class="num">Customers replied</th><th scope="col" class="num">Did not reply</th>
            <th scope="col" class="num">Response</th><th scope="col" class="num">Delivery</th><th scope="col" class="num">Read rate</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $c): $synced = $c['recipients_synced_at'] !== null; ?>
            <tr>
                <td data-label="Campaign"><a href="<?= e($ctx->url('/watomate-report/campaigns/' . $c['id'])) ?>"><strong><?= e($c['name']) ?></strong></a>
                    <span class="sub mono" title="Whatomate campaign ID"><?= e($c['campaign_id']) ?></span>
                    <span class="sub"><?= e($c['org_name']) ?><?= $c['whatsapp_account'] !== '' ? ' · ' . e($c['whatsapp_account']) : '' ?> · <?= e($c['status']) ?><?= (int) $c['removed_in_whatomate'] === 1 ? ' · removed in Whatomate' : '' ?></span></td>
                <td data-label="Template"><?= e($c['template_name'] !== '' ? $c['template_name'] : '—') ?></td>
                <td data-label="Date" class="nowrap"><?= e(Time::local($c['campaign_date'], $tz, 'd M Y, H:i')) ?></td>
                <td class="num" data-label="Recipients"><?= e(number_format((int) $c['total_recipients'])) ?></td>
                <td class="num" data-label="Sent"><?= e(number_format((int) $c['sent_count'])) ?></td>
                <td class="num" data-label="Delivered"><?= e(number_format((int) $c['delivered_count'])) ?></td>
                <td class="num" data-label="Read"><?= e(number_format((int) $c['read_count'])) ?></td>
                <td class="num" data-label="Failed"><?= e(number_format((int) $c['failed_count'])) ?></td>
                <td class="num" data-label="Replies"><?= $synced ? e(number_format((int) $c['replies'])) : '<span class="muted" title="Recipients not synced yet">—</span>' ?></td>
                <td class="num" data-label="Customers replied"><?= $synced ? e(number_format((int) $c['repliers'])) : '—' ?></td>
                <td class="num" data-label="Did not reply"><?= $synced ? e(Format::num($c['non_responders'])) : '—' ?></td>
                <td class="num" data-label="Response"><strong><?= e(Format::pct($c['response_rate'])) ?></strong></td>
                <td class="num" data-label="Delivery"><?= e(Format::pct($c['delivery_rate'])) ?></td>
                <td class="num" data-label="Read rate"><?= e(Format::pct($c['read_rate'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <th scope="row" colspan="3">All campaigns in the period</th>
            <td class="num"><?= e(number_format((int) $summary['recipients'])) ?></td><td class="num"><?= e(number_format((int) $summary['sent'])) ?></td>
            <td class="num"><?= e(number_format((int) $summary['delivered'])) ?></td><td class="num"><?= e(number_format((int) $summary['read_n'])) ?></td>
            <td class="num"><?= e(number_format((int) $summary['failed'])) ?></td><td class="num"><?= e(number_format((int) $summary['replies'])) ?></td>
            <td class="num"><?= e(number_format((int) $summary['repliers'])) ?></td><td class="num"><?= e(Format::num($summary['non_responders'])) ?></td>
            <td class="num"><strong><?= e(Format::pct($summary['response_rate'])) ?></strong></td><td class="num"><?= e(Format::pct($summary['delivery_rate'])) ?></td>
            <td class="num"><?= e(Format::pct($summary['read_rate'])) ?></td>
        </tr></tfoot>
    </table>
</div>
<?= $view->partial('partials/pagination', ['page' => $page, 'pages' => $pages, 'path' => '/watomate-report/campaigns', 'query' => $q + ['sort' => $sort], 'ctx' => $ctx]) ?>
<?php endif; ?>
