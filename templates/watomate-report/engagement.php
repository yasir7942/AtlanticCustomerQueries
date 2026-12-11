<?php
use App\WatomateReport\Format;

/** @var \App\WatomateReport\Period $period @var \App\WatomateReport\ReportFilter $filter */
$q = $period->query() + $filter->query();
$s = $summary;
$kpi = fn (string $label, $value, string $kind = 'count', string $hint = ''): string => $view->partial('watomate-report/kpi', compact('label', 'value', 'kind', 'hint'));
$link = fn (string $engagement): string => $ctx->url('/watomate-report/engagement', array_diff_key($q, ['engagement' => 1, 'page' => 1]) + ($engagement !== '' ? ['engagement' => $engagement] : []));
$actions = '<a class="btn" href="' . e($ctx->url('/watomate-report/engagement/export', $q)) . '">Download CSV</a> <a class="btn" href="' . e($ctx->url('/watomate-report/engagement/export', $q + ['format' => 'xlsx'])) . '">Download Excel</a>';
?>
<?= $view->partial('watomate-report/tabs', ['ctx' => $ctx, 'tab' => $tab, 'canManage' => $canManage, 'period' => $period, 'filter' => $filter, 'coverage' => $coverage,
    'heading' => 'Customer replies & engagement', 'intro' => 'How customers respond after receiving a campaign: who replied, how many times, how quickly, and whether the conversation continued.', 'actions' => $actions]) ?>
<?= $view->partial('watomate-report/filters', ['ctx' => $ctx, 'period' => $period, 'filter' => $filter, 'action' => '/watomate-report/engagement', 'orgs' => $orgs,
    'campaignOptions' => $campaignOptions, 'templateOptions' => $templateOptions, 'accountOptions' => $accountOptions, 'show' => ['campaign', 'template', 'engagement', 'q']]) ?>

<div class="wr-kpis">
    <?= $kpi('Customers who replied', $s['repliers']) ?>
    <?= $kpi('Total replies', $s['replies']) ?>
    <?= $kpi('Replied several times', $s['multiple']) ?>
    <?= $kpi('Replied, did not continue', ($s['replied_sends'] ?? 0) - ($s['ongoing'] ?? 0)) ?>
    <?= $kpi('Ongoing conversations', $s['ongoing']) ?>
    <?= $kpi('Quoted / answered the campaign', $s['quoted'], 'count', 'Strongest link to the campaign') ?>
    <?= $kpi('Average time to first reply', $s['avg_response'], 'minutes') ?>
    <?= $kpi('No reply', $s['no_reply'], 'count', 'Successful sends without a reply') ?>
</div>
<nav class="wr-chips" aria-label="Quick engagement filters">
    <a href="<?= e($link('')) ?>"<?= $filter->engagement === '' ? ' aria-current="true"' : '' ?>>All sends</a>
    <?php foreach (\App\WatomateReport\ReportFilter::ENGAGEMENT as $k => $label): ?>
        <a href="<?= e($link($k)) ?>"<?= $filter->engagement === $k ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>
<p class="muted small"><?= e(number_format($total)) ?> campaign send(s) in <?= e($period->label()) ?>. Open a customer to see their complete stored WhatsApp conversation.</p>
<?= $view->partial('watomate-report/engagement-table', ['ctx' => $ctx, 'rows' => $rows, 'showCampaign' => true]) ?>
<?= $view->partial('partials/pagination', ['page' => $page, 'pages' => $pages, 'path' => '/watomate-report/engagement', 'query' => $q, 'ctx' => $ctx]) ?>
