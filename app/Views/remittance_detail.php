<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4">Remittance <?= e($number !== '' ? $number : '(not labelled)') ?></h1>
    </div>
    <a href="/payments/remittances/view?no=<?= e(urlencode($number)) ?>&amp;csv=1" class="btn btn-outline-secondary btn-sm">Download CSV</a>
</div>

<p class="small text-muted"><?= count($rows) ?> order(s) &middot; <?= e(money(array_sum(array_column($rows, 'amount')))) ?> in total</p>

<div class="table-responsive"><table class="table table-sm bg-white small align-middle">
    <tr><th>AWB</th><th>Order</th><th>Customer</th><th class="text-end">Paid</th><th class="text-end">Order amount</th><th>Date</th><th>Result</th></tr>
    <?php foreach ($rows as $r): ?>
        <tr>
            <td><?= e($r['awb_number']) ?></td>
            <td><?php if ($r['order_id']): ?><a href="/orders/view?id=<?= (int) $r['order_id'] ?>"><?= e($r['order_number']) ?></a><?php else: ?><span class="text-muted">not in OrderPilot</span><?php endif; ?></td>
            <td><?= e($r['shipping_name'] ?? '') ?></td>
            <td class="text-end"><?= e(money($r['amount'])) ?></td>
            <td class="text-end"><?= $r['expected_amount'] !== null ? e(money($r['expected_amount'])) : '' ?></td>
            <td><?= e($r['remitted_on'] ?? '') ?></td>
            <td><?= e(str_replace('_', ' ', $r['match_status'])) ?></td>
        </tr>
    <?php endforeach; ?>
</table></div>
