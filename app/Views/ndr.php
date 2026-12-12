<h1 class="h4 mb-3">Failed deliveries (NDR)</h1>

<ul class="nav nav-tabs mb-3">
    <?php foreach (['open' => 'Needs action', 'asked' => 'Action sent to Delhivery', 'done' => 'Closed'] as $key => $label): ?>
        <li class="nav-item"><a class="nav-link <?= $tab === $key ? 'active' : '' ?>" href="/ndr?tab=<?= $key ?>"><?= $label ?></a></li>
    <?php endforeach; ?>
</ul>

<?php foreach ($cases as $c): ?>
    <?php
    $phone   = substr(preg_replace('/\D/', '', $c['shipping_phone']), -10);
    $message = rawurlencode('Hi ' . $c['shipping_name'] . ', your BabyZone order ' . $c['order_number'] . ' could not be delivered today. Please confirm a good time to deliver or reply here.');
    $canRe   = in_array($c['status_code'], DelhiveryClient::REATTEMPT_CODES, true);
    $canDefer = in_array($c['status_code'], DelhiveryClient::DEFER_CODES, true);
    ?>
    <div class="card mb-3">
        <div class="card-body">
            <div class="d-flex justify-content-between">
                <div>
                    <strong><a href="/orders/view?id=<?= $c['order_id'] ?>"><?= e($c['order_number']) ?></a></strong>
                    · AWB <?= e($c['awb_number']) ?> · <?= $c['payment_method'] === 'cod' ? 'COD ' . e(money($c['total'])) : 'Prepaid' ?>
                    <br><?= e($c['shipping_name']) ?> · <?= e($c['shipping_phone']) ?> · <?= e($c['shipping_address']) ?>
                </div>
                <div class="text-end">
                    <span class="badge text-bg-warning"><?= e($c['status_code']) ?></span>
                    <span class="badge text-bg-light">Attempts: <?= (int) $c['attempts'] ?></span>
                </div>
            </div>
            <p class="mb-2 mt-2"><strong>Reason:</strong> <?= e($c['reason']) ?></p>
            <?php if ($c['action_note']): ?><p class="text-success mb-2"><?= e($c['action_note']) ?></p><?php endif; ?>

            <?php if (in_array($c['status'], ['open', 'action_requested'], true)): ?>
                <div class="d-flex flex-wrap gap-2 align-items-end">
                    <a class="btn btn-sm btn-success" target="_blank" rel="noopener" href="https://wa.me/91<?= e($phone) ?>?text=<?= $message ?>">WhatsApp customer</a>

                    <?php if ($canRe): ?>
                        <form method="post" action="/ndr/action" class="m-0">
                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                            <input type="hidden" name="case_id" value="<?= $c['id'] ?>">
                            <input type="hidden" name="act" value="RE-ATTEMPT">
                            <button class="btn btn-sm btn-primary">Re-attempt delivery</button>
                        </form>
                    <?php endif; ?>

                    <?php if ($canDefer): ?>
                        <form method="post" action="/ndr/action" class="d-flex gap-1 m-0">
                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                            <input type="hidden" name="case_id" value="<?= $c['id'] ?>">
                            <input type="hidden" name="act" value="DEFER_DLV">
                            <input type="date" name="date" class="form-control form-control-sm" min="<?= date('Y-m-d', strtotime('+1 day')) ?>" max="<?= date('Y-m-d', strtotime('+6 days')) ?>" required>
                            <button class="btn btn-sm btn-outline-primary text-nowrap">Reschedule</button>
                        </form>
                    <?php endif; ?>

                    <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#edit<?= $c['id'] ?>">Fix details</button>

                    <form method="post" action="/ndr/resolve" class="m-0" onsubmit="return confirm('Close this case without telling Delhivery?')">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="case_id" value="<?= $c['id'] ?>">
                        <button class="btn btn-sm btn-outline-dark">Mark solved</button>
                    </form>
                </div>

                <div class="collapse mt-3" id="edit<?= $c['id'] ?>">
                    <form method="post" action="/ndr/action" class="row g-2">
                        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                        <input type="hidden" name="case_id" value="<?= $c['id'] ?>">
                        <input type="hidden" name="act" value="EDIT_DETAILS">
                        <div class="col-md-3"><input name="name" class="form-control form-control-sm" value="<?= e($c['shipping_name']) ?>" required></div>
                        <div class="col-md-2"><input name="phone" class="form-control form-control-sm" value="<?= e($c['shipping_phone']) ?>" required></div>
                        <div class="col-md-5"><input name="address" class="form-control form-control-sm" value="<?= e($c['shipping_address']) ?>" required></div>
                        <div class="col-md-2"><button class="btn btn-sm btn-outline-primary w-100">Send to Delhivery</button></div>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>

<?php if (!$cases): ?><p class="text-muted">Nothing here.</p><?php endif; ?>
