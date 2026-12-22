<?php
/**
 * Needs $page and $pages. Keeps the current filters in the links.
 * Optional: $perOptions (list of page sizes) and $per (current one) add the "Show 25 50 80 100" buttons.
 */
$showPer = !empty($perOptions);
?>
<?php if ($pages > 1 || $showPer): ?>
    <div class="pager-row d-print-none">
        <?php if ($pages > 1): ?>
            <nav><ul class="pagination pagination-sm mb-0">
                <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= e(queryWith(['page' => $page - 1])) ?>">Previous</a></li>
                <li class="page-item disabled"><span class="page-link">Page <?= $page ?> of <?= $pages ?></span></li>
                <li class="page-item <?= $page >= $pages ? 'disabled' : '' ?>"><a class="page-link" href="<?= e(queryWith(['page' => $page + 1])) ?>">Next</a></li>
            </ul></nav>
        <?php endif; ?>
        <?php if ($showPer): ?>
            <div class="per-group" role="group" aria-label="Rows per page">
                <span class="per-label">Show</span>
                <?php foreach ($perOptions as $n): ?>
                    <a class="btn btn-sm <?= (int) $per === (int) $n ? 'btn-primary' : 'btn-outline-secondary' ?>" href="<?= e(queryWith(['per' => $n, 'page' => null])) ?>"><?= (int) $n ?></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>
