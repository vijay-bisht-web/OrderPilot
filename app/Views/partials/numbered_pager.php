<?php
/** Numbered pages with first/last and "..." gaps. Needs $page and $pages. Keeps the current filters in the links. */
if ($pages <= 1) { return; }

$numbers = array_unique(array_filter([1, 2, $page - 1, $page, $page + 1, $pages - 1, $pages], fn ($n) => $n >= 1 && $n <= $pages));
sort($numbers);
?>
<nav class="d-print-none" aria-label="Pages"><ul class="pagination pagination-sm mb-0">
    <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= e(queryWith(['page' => $page - 1])) ?>">Previous</a></li>
    <?php $prev = 0; foreach ($numbers as $n): ?>
        <?php if ($n - $prev > 1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
        <li class="page-item <?= $n === $page ? 'active' : '' ?>"><a class="page-link" href="<?= e(queryWith(['page' => $n])) ?>"><?= $n ?></a></li>
        <?php $prev = $n; ?>
    <?php endforeach; ?>
    <li class="page-item <?= $page >= $pages ? 'disabled' : '' ?>"><a class="page-link" href="<?= e(queryWith(['page' => $page + 1])) ?>">Next</a></li>
</ul></nav>
