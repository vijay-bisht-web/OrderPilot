<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4">Remittances</h1>
    </div>
    <form method="post" action="/payments/sync" data-confirm="Read the last 14 days of shipments from Delhivery now? This can take a minute.">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <button class="btn btn-primary btn-sm">Sync Delhivery shipments</button>
    </form>
</div>

<p class="small text-muted">Each row is one Delhivery remittance number. Click it to see the orders and AWBs paid inside it. Delhivery does not give remittances to apps by API, so upload each remittance report on the <a href="/payments">Payments</a> page; the file name (R6340…) or a number you type is saved with it.</p>

<?php if (!$groups): ?>
    <div class="card"><div class="card-body text-muted">No remittances imported yet.</div></div>
<?php else: ?>
    <div class="table-responsive"><table class="table table-sm bg-white small align-middle">
        <tr><th>Remittance number</th><th>Date</th><th>Transaction ID</th><th class="text-end">Orders</th><th class="text-end">Total</th><th>Check</th></tr>
        <?php foreach ($groups as $g): ?>
            <tr>
                <td><a href="/payments/remittances/view?no=<?= e(urlencode($g['number'])) ?>"><?= e($g['number'] !== '' ? $g['number'] : 'Not labelled') ?></a></td>
                <td><?= e($g['on_date'] ?? '') ?></td>
                <td><?= e($g['utr'] ?? '') ?></td>
                <td class="text-end"><?= (int) $g['orders'] ?></td>
                <td class="text-end"><?= e(money($g['total'])) ?></td>
                <td><?= (int) $g['problems'] > 0 ? '<span class="badge text-bg-warning">' . (int) $g['problems'] . ' to check</span>' : '<span class="badge text-bg-success">OK</span>' ?></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
<?php endif; ?>
