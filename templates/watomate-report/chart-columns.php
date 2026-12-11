<?php
/**
 * Vertical columns for a distribution (e.g. response times), CSP-safe SVG.
 * @var string $id @var string $title @var list<string> $labels @var list<int> $values @var string $note (optional)
 */
$note ??= '';
$n = count($values);
$max = max(1, ...($values ?: [0]));
$total = array_sum($values);
$W = 1000; $H = 220; $padB = 34; $padT = 22;
$slot = $n > 0 ? $W / $n : $W;
$barW = min(110.0, $slot * 0.62);
$plotH = $H - $padB - $padT;
?>
<figure class="chart wr-chart" aria-labelledby="<?= e($id) ?>-title">
    <figcaption class="chart-head">
        <h2 id="<?= e($id) ?>-title" class="h3"><?= e($title) ?></h2>
        <span class="muted small"><?= e($note !== '' ? $note : number_format($total) . ' total') ?></span>
    </figcaption>
    <?php if ($total === 0): ?>
        <p class="muted wr-empty-chart">No data for this period.</p>
    <?php else: ?>
    <svg class="chart-svg" viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="<?= e($title) ?>" preserveAspectRatio="none">
        <?php foreach ($values as $i => $v):
            $h = $v / $max * $plotH;
            $x = $i * $slot + ($slot - $barW) / 2;
            $share = $total > 0 ? round($v / $total * 100) : 0;
            $tip = $labels[$i] . ': ' . number_format($v) . ' (' . $share . '%)'; ?>
            <rect class="wr-fill wr-f2" x="<?= round($x, 1) ?>" y="<?= round($padT + $plotH - $h, 1) ?>" width="<?= round($barW, 1) ?>" height="<?= round(max($h, $v > 0 ? 1.5 : 0), 1) ?>" data-tip="<?= e($tip) ?>" tabindex="0"><title><?= e($tip) ?></title></rect>
            <text class="chart-axis" x="<?= round($i * $slot + $slot / 2, 1) ?>" y="<?= round($padT + $plotH - $h - 6, 1) ?>" text-anchor="middle"><?= e(number_format($v)) ?></text>
            <text class="chart-axis" x="<?= round($i * $slot + $slot / 2, 1) ?>" y="<?= $H - 10 ?>" text-anchor="middle"><?= e($labels[$i]) ?></text>
        <?php endforeach; ?>
    </svg>
    <?php endif; ?>
</figure>
