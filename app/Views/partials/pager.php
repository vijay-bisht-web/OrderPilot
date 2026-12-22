<?php
/** Needs $page and $pages. Keeps the current filters in the links. Always offers the "Show 25 50 75 100" buttons. */
?>
<div class="pager-row d-print-none">
    <?php if ($pages > 1): ?>
        <nav><ul class="pagination pagination-sm mb-0">
            <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= e(queryWith(['page' => $page - 1])) ?>">Previous</a></li>
            <li class="page-item disabled"><span class="page-link">Page <?= $page ?> of <?= $pages ?></span></li>
            <li class="page-item <?= $page >= $pages ? 'disabled' : '' ?>"><a class="page-link" href="<?= e(queryWith(['page' => $page + 1])) ?>">Next</a></li>
        </ul></nav>
    <?php else: ?>
        <span></span>
    <?php endif; ?>
    <?php require __DIR__ . '/per_page.php'; ?>
</div>
