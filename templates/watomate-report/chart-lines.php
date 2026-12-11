<?php
/**
 * Multi-series line chart (inline SVG, CSP-safe: classes only, no inline styles or scripts).
 * Each x position has an invisible hover/focus column whose data-tip lists every series value.
 *
 * @var string $id unique id @var string $title
 * @var array<string, array<string, int|float>> $series x label (Y-m-d) => [series key => value]
 * @var array<string, string> $keys series key => legend label (max 4; colours wr-s1..wr-s4)
 * @var string $note optional text next to the title
 */
$note ??= '';
$labels = array_keys($series);
$n = count($labels);
$keyList = array_keys($keys);
$max = 0;
foreach ($series as $vals) {
    foreach ($keyList as $k) {
        $max = max($max, (float) ($vals[$k] ?? 0));
    }
}
$axisMax = $max <= 4 ? 4 : (function (float $m): float {
    $mag = 10 ** floor(log10($m));
    foreach ([1, 2, 2.5, 5, 10] as $s) {
        if ($s * $mag >= $m) {
            return $s * $mag;
        }
    }
    return 10 * $mag;
})($max);
$W = 1000; $H = 240; $padL = 44; $padR = 8; $padT = 10; $padB = 26;
$plotW = $W - $padL - $padR; $plotH = $H - $padT - $padB;
$x = static fn (int $i): float => $padL + ($n <= 1 ? $plotW / 2 : $i * $plotW / ($n - 1));
$y = static fn (float $v): float => $padT + $plotH - ($v / $axisMax) * $plotH;
$f = static fn (float $v): string => (string) round($v, 1);
$fmtLabel = static function (string $l): string {
    $d = date_create($l);
    return $d ? $d->format('d M') : $l;
};
$ticks = [0, $axisMax / 2, $axisMax];
$labelIdx = $n <= 1 ? [0] : array_values(array_unique([0, intdiv($n - 1, 4), intdiv($n - 1, 2), intdiv(3 * ($n - 1), 4), $n - 1]));
$total = [];
foreach ($keyList as $k) {
    $total[$k] = array_sum(array_map(static fn ($v) => (float) ($v[$k] ?? 0), $series));
}
?>
<figure class="chart wr-chart" aria-labelledby="<?= e($id) ?>-title">
    <figcaption class="chart-head">
        <h2 id="<?= e($id) ?>-title" class="h3"><?= e($title) ?></h2>
        <?php if ($note !== ''): ?><span class="muted small"><?= e($note) ?></span><?php endif; ?>
    </figcaption>
    <ul class="legend" aria-label="Legend">
        <?php $i = 0; foreach ($keys as $k => $label): $i++; ?>
            <li><span class="swatch wr-sw<?= $i ?>" aria-hidden="true"></span><?= e($label) ?> <span class="muted">(<?= e(number_format($total[$k])) ?>)</span></li>
        <?php endforeach; ?>
    </ul>
    <?php if ($n === 0 || $max <= 0): ?>
        <p class="muted wr-empty-chart">No data for this period.</p>
    <?php else: ?>
    <svg class="chart-svg" viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="<?= e($title) ?>" preserveAspectRatio="none">
        <?php foreach ($ticks as $t): ?>
            <line class="chart-grid" x1="<?= $padL ?>" x2="<?= $W - $padR ?>" y1="<?= $f($y($t)) ?>" y2="<?= $f($y($t)) ?>"></line>
            <text class="chart-axis" x="<?= $padL - 6 ?>" y="<?= $f($y($t) + 4) ?>" text-anchor="end"><?= e(number_format($t)) ?></text>
        <?php endforeach; ?>
        <?php $i = 0; foreach ($keyList as $k): $i++;
            $pts = [];
            foreach ($labels as $j => $l) {
                $pts[] = $f($x($j)) . ',' . $f($y((float) ($series[$l][$k] ?? 0)));
            } ?>
            <polyline class="wr-line wr-s<?= $i ?>" points="<?= e(implode(' ', $pts)) ?>"></polyline>
            <?php if ($n <= 62): foreach ($labels as $j => $l): ?>
                <circle class="wr-dot wr-s<?= $i ?>" cx="<?= $f($x($j)) ?>" cy="<?= $f($y((float) ($series[$l][$k] ?? 0))) ?>" r="3"></circle>
            <?php endforeach; endif; ?>
        <?php endforeach; ?>
        <?php foreach ($labels as $j => $l):
            $tip = $fmtLabel($l) . ': ' . implode(' · ', array_map(static fn ($k) => $keys[$k] . ' ' . number_format((float) ($series[$l][$k] ?? 0)), $keyList));
            $w = $n <= 1 ? $plotW : $plotW / ($n - 1); ?>
            <rect class="wr-hit" x="<?= $f(max($padL, $x($j) - $w / 2)) ?>" y="<?= $padT ?>" width="<?= $f($w) ?>" height="<?= $plotH ?>" data-tip="<?= e($tip) ?>" tabindex="0"><title><?= e($tip) ?></title></rect>
        <?php endforeach; ?>
        <?php foreach ($labelIdx as $j): ?>
            <text class="chart-axis" x="<?= $f($x($j)) ?>" y="<?= $H - 6 ?>" text-anchor="<?= $j === 0 ? 'start' : ($j === $n - 1 ? 'end' : 'middle') ?>"><?= e($fmtLabel($labels[$j])) ?></text>
        <?php endforeach; ?>
    </svg>
    <?php endif; ?>
</figure>
