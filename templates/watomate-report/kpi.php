<?php
/**
 * One KPI tile. Null means "not available" (shown as —), never as 0.
 * @var string $label @var int|float|null $value @var string $kind count|pct|minutes|decimal
 * @var int|float|null $prev previous-period value (optional) @var string $hint (optional)
 */
$kind ??= 'count';
$prev ??= null;
$hint ??= '';
$fmt = static function ($v) use ($kind): string {
    if ($v === null) {
        return '—';
    }
    return match ($kind) {
        'pct' => round((float) $v * 100, 1) . '%',
        'minutes' => \App\WatomateReport\Format::duration((float) $v),
        'decimal' => (string) round((float) $v, 2),
        default => number_format((float) $v),
    };
};
$delta = null;
if ($prev !== null && $value !== null) {
    if ($kind === 'pct') {
        $delta = round(((float) $value - (float) $prev) * 100, 1);
        $deltaText = ($delta > 0 ? '+' : '') . $delta . ' pts';
    } elseif ((float) $prev > 0) {
        $delta = round(((float) $value - (float) $prev) / (float) $prev * 100);
        $deltaText = ($delta > 0 ? '+' : '') . $delta . '%';
    }
}
?>
<div class="wr-kpi">
    <span class="kpi-label"><?= e($label) ?></span>
    <span class="kpi-value"><?= e($fmt($value)) ?></span>
    <?php if ($delta !== null): ?>
        <span class="wr-delta <?= $delta > 0 ? 'wr-delta-up' : ($delta < 0 ? 'wr-delta-down' : '') ?>" title="Previous period: <?= e($fmt($prev)) ?>"><?= e($deltaText) ?> <span class="muted">vs previous</span></span>
    <?php elseif ($prev !== null && $value !== null): ?>
        <span class="wr-delta muted">Previous: <?= e($fmt($prev)) ?></span>
    <?php endif; ?>
    <?php if ($hint !== ''): ?><span class="kpi-share"><?= e($hint) ?></span><?php endif; ?>
</div>
