<?php
use App\Support\Time;
use App\WatomateReport\Format;

/** Campaign sends with reply details. @var list<array> $rows @var bool $showCampaign */
$tz = $ctx->timezone();
$t = static fn (?string $v): string => $v === null ? '' : Time::local($v, $tz, 'd M Y, H:i');
?>
<?php if ($rows === []): ?>
    <div class="empty"><p>No matching campaign sends.</p></div>
<?php else: ?>
<div class="table-wrap">
    <table class="table table-compact wr-table">
        <thead><tr>
            <th scope="col">Customer</th>
            <?php if ($showCampaign): ?><th scope="col">Campaign</th><?php endif; ?>
            <th scope="col">Sent</th><th scope="col">Status</th><th scope="col">Engagement</th>
            <th scope="col" class="num">Replies</th><th scope="col">First reply</th><th scope="col">Response time</th><th scope="col">Last reply</th>
            <th scope="col">First reply message</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td data-label="Customer">
                    <?php if (!empty($r['contact_ref'])): ?>
                        <a href="<?= e($ctx->url('/watomate-report/customers/' . $r['contact_ref'])) ?>"><strong><?= e($r['customer_name'] !== '' ? $r['customer_name'] : 'Customer') ?></strong></a>
                    <?php else: ?>
                        <strong><?= e($r['customer_name'] !== '' ? $r['customer_name'] : 'Customer') ?></strong>
                    <?php endif; ?>
                    <span class="sub"><bdi><?= e($r['customer_phone']) ?></bdi><?= empty($r['contact_id']) ? ' · not matched to a Whatomate contact yet' : '' ?></span>
                </td>
                <?php if ($showCampaign): ?>
                    <td data-label="Campaign"><a href="<?= e($ctx->url('/watomate-report/campaigns/' . $r['campaign_ref'])) ?>"><?= e($r['campaign_name']) ?></a><span class="sub"><?= e($r['template_name']) ?></span></td>
                <?php endif; ?>
                <td data-label="Sent" class="nowrap"><?= e($t($r['sent_at']) ?: '—') ?></td>
                <td data-label="Status"><?= e($r['status'] ?: 'pending') ?><?php if (!empty($r['error_message'])): ?><span class="sub" title="<?= e($r['error_message']) ?>"><?= e(mb_strimwidth((string) $r['error_message'], 0, 60, '…')) ?></span><?php endif; ?></td>
                <td data-label="Engagement"><span class="status <?= e(Format::engagementClass($r['engagement'])) ?>"><?= e($r['engagement']) ?></span>
                    <?php if ($r['reply_source'] !== null): ?><span class="sub"><?= e(Format::source($r['reply_source'])) ?></span><?php endif; ?></td>
                <td class="num" data-label="Replies"><?= e((int) $r['reply_count']) ?></td>
                <td data-label="First reply" class="nowrap"><?= e($t($r['first_reply_at']) ?: '—') ?></td>
                <td data-label="Response time"><?= e(Format::duration($r['response_seconds'])) ?></td>
                <td data-label="Last reply" class="nowrap"><?= e($t($r['last_reply_at']) ?: '—') ?></td>
                <td data-label="First reply message" class="wr-text"><?= $r['first_reply_text'] !== null && $r['first_reply_text'] !== '' ? '<bdi>' . e(mb_strimwidth((string) $r['first_reply_text'], 0, 160, '…')) . '</bdi>' : '<span class="muted">' . ($r['first_reply_at'] !== null ? '(no text)' : '—') . '</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
