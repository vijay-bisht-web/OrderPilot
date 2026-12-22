<?php /** The "Show 25 50 75 100" buttons. Used by both pagers. */ ?>
<div class="per-group" role="group" aria-label="Rows per page">
    <span class="per-label">Show</span>
    <?php foreach (pageSizes() as $n): ?>
        <a class="btn btn-sm <?= perPage() === $n ? 'btn-primary' : 'btn-outline-secondary' ?>" href="<?= e(queryWith(['per' => $n, 'page' => null])) ?>"><?= $n ?></a>
    <?php endforeach; ?>
</div>
