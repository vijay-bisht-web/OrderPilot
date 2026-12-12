<?php /** Needs $page and $pages. Keeps the current filters in the links. */ ?>
<?php if ($pages > 1): ?>
    <nav class="d-print-none"><ul class="pagination pagination-sm">
        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= e(queryWith(['page' => $page - 1])) ?>">Previous</a></li>
        <li class="page-item disabled"><span class="page-link">Page <?= $page ?> of <?= $pages ?></span></li>
        <li class="page-item <?= $page >= $pages ? 'disabled' : '' ?>"><a class="page-link" href="<?= e(queryWith(['page' => $page + 1])) ?>">Next</a></li>
    </ul></nav>
<?php endif; ?>
