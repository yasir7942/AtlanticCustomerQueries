<?php
/**
 * Horizontal bar list (HTML + small inline SVG bars, CSP-safe).
 * @var string $id @var string $title @var string $note (optional)
 * @var list<array{label: string, value: float|int|null, display: string, href?: string, tip?: string, sub?: string}> $rows
 * @var string $color s1..s4 @var float|null $max (optional; default largest value)
 */
$note ??= '';
$color ??= 's1';
$values = array_filter(array_map(static fn (array $r) => $r['value'], $rows), static fn ($v) => $v !== null);
$max ??= $values === [] ? 1.0 : max(0.000001, (float) max($values));
?>
<section class="panel wr-bars" aria-labelledby="<?= e($id) ?>-title">
    <div class="panel-head">
        <h2 id="<?= e($id) ?>-title" class="h3"><?= e($title) ?></h2>
        <?php if ($note !== ''): ?><span class="muted small"><?= e($note) ?></span><?php endif; ?>
    </div>
    <?php if ($rows === []): ?>
        <p class="muted">No data for this period.</p>
    <?php else: ?>
        <ul class="barlist">
            <?php foreach ($rows as $r):
                $w = $r['value'] === null ? 0 : max(0, min(100, (float) $r['value'] / $max * 100));
                $tip = $r['tip'] ?? ($r['label'] . ': ' . $r['display']);
                $tag = isset($r['href']) ? 'a' : 'div'; ?>
                <li>
                    <<?= $tag ?><?= isset($r['href']) ? ' href="' . e($r['href']) . '"' : '' ?> title="<?= e($tip) ?>" class="wr-bar-row">
                        <span class="barlist-name"><?= e($r['label']) ?><?php if (!empty($r['sub'])): ?> <span class="muted small"><?= e($r['sub']) ?></span><?php endif; ?></span>
                        <span class="barlist-value"><?= e($r['display']) ?></span>
                        <svg class="barlist-bar" viewBox="0 0 100 8" preserveAspectRatio="none" aria-hidden="true">
                            <rect class="barlist-track" x="0" y="0" width="100" height="8"></rect>
                            <?php if ($w > 0): ?><rect class="wr-fill wr-f<?= e(substr($color, 1)) ?>" x="0" y="0" width="<?= round($w, 2) ?>" height="8"></rect><?php endif; ?>
                        </svg>
                    </<?= $tag ?>>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
