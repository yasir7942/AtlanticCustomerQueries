<?php
/**
 * Period and dimension filters (GET form).
 * @var \App\WatomateReport\Period $period @var \App\WatomateReport\ReportFilter $filter
 * @var string $action @var list<string> $show which extra filters: campaign, template, account, q, engagement, granularity
 */
$show ??= ['campaign', 'template', 'account'];
?>
<form method="get" action="<?= e($ctx->url($action)) ?>" class="toolbar wr-filters" aria-label="Report filters">
    <div class="field field-inline">
        <label for="period">Period</label>
        <select id="period" name="period" data-period-select>
            <?php foreach (\App\WatomateReport\Period::OPTIONS as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $k === $period->key ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field field-inline" data-custom-range>
        <label for="from">From</label>
        <input type="date" id="from" name="from" value="<?= e($period->from) ?>">
    </div>
    <div class="field field-inline" data-custom-range>
        <label for="to">To</label>
        <input type="date" id="to" name="to" value="<?= e($period->to) ?>">
    </div>
    <?php if (count($orgs) > 1): ?>
        <div class="field field-inline">
            <label for="org">Organization</label>
            <select id="org" name="org">
                <option value="">All organizations</option>
                <?php foreach ($orgs as $o): ?>
                    <option value="<?= e($o['id']) ?>"<?= $filter->org === $o['id'] ? ' selected' : '' ?>><?= e($o['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>
    <?php if (in_array('campaign', $show, true)): ?>
        <div class="field field-inline">
            <label for="campaign">Campaign</label>
            <select id="campaign" name="campaign">
                <option value="">All campaigns</option>
                <?php foreach ($campaignOptions as $c): ?>
                    <option value="<?= e($c['id']) ?>"<?= $filter->campaign === $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?> (<?= e(\App\Support\Time::local($c['date'], $ctx->timezone(), 'd M Y')) ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>
    <?php if (in_array('template', $show, true) && $templateOptions): ?>
        <div class="field field-inline">
            <label for="template">Template</label>
            <select id="template" name="template">
                <option value="">All templates</option>
                <?php foreach ($templateOptions as $t): ?>
                    <option value="<?= e($t) ?>"<?= $filter->template === $t ? ' selected' : '' ?>><?= e($t) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>
    <?php if (in_array('account', $show, true) && count($accountOptions) > 1): ?>
        <div class="field field-inline">
            <label for="account">WhatsApp number</label>
            <select id="account" name="account">
                <option value="">All numbers</option>
                <?php foreach ($accountOptions as $a): ?>
                    <option value="<?= e($a) ?>"<?= $filter->account === $a ? ' selected' : '' ?>><?= e($a) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>
    <?php if (in_array('engagement', $show, true)): ?>
        <div class="field field-inline">
            <label for="engagement">Engagement</label>
            <select id="engagement" name="engagement">
                <option value="">All sends</option>
                <?php foreach (\App\WatomateReport\ReportFilter::ENGAGEMENT as $k => $label): ?>
                    <option value="<?= e($k) ?>"<?= $filter->engagement === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>
    <?php if (in_array('granularity', $show, true)): ?>
        <div class="field field-inline">
            <label for="granularity">Trend by</label>
            <select id="granularity" name="granularity">
                <?php foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month'] as $k => $label): ?>
                    <option value="<?= e($k) ?>"<?= $filter->granularity === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>
    <?php if (in_array('q', $show, true)): ?>
        <div class="field field-inline">
            <label for="q">Customer</label>
            <input type="search" id="q" name="q" value="<?= e($filter->q) ?>" placeholder="Name or number" maxlength="100">
        </div>
    <?php endif; ?>
    <button type="submit" class="btn">Apply</button>
    <p class="toolbar-note"><?= e($period->label()) ?> · <?= e($ctx->timezone()) ?></p>
</form>
