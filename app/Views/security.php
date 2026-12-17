<?php
$kindLabel = ['probe' => ['Trap address', 'danger'], 'scanner' => ['Hacking tool / scanner', 'danger'], 'injection' => ['Attack text', 'danger'],
              'traversal' => ['Folder escape', 'danger'], 'webhook' => ['Forged webhook', 'warning'], 'manual' => ['Blocked by you', 'secondary']];
?>
<div class="d-flex flex-wrap align-items-end justify-content-between gap-2 mb-3">
    <div>
        <h1 class="h4 mb-1">Security</h1>
        <p class="text-muted mb-0">The Shield watches every visit. Anyone who behaves like an attacker is blocked and sees only fake errors.</p>
    </div>
</div>

<?php if (!$ready): ?>
    <div class="alert alert-warning">The Shield needs one database update. In phpMyAdmin open <code>orderpilot</code> &rarr; <strong>Import</strong> and import
        <code>database\migrations\005_shield.sql</code>. Until then it stays switched off and nothing is blocked.</div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <?php foreach ([['Blocked right now', $stats['blocked_now']], ['Attacks today', $stats['today']], ['Attacks, last 7 days', $stats['week']], ['Fake errors served', $stats['fooled']]] as [$label, $value]): ?>
        <div class="col-6 col-lg-3"><div class="stat"><div class="stat-label"><?= e($label) ?></div><div class="stat-value"><?= number_format((int) $value) ?></div></div></div>
    <?php endforeach; ?>
</div>

<div class="card mb-3"><div class="card-body">
    <h2 class="h6 mb-2">Your protection</h2>
    <ul class="mb-0 small">
        <li>Your address now: <code><?= e($myIp) ?></code>. <?= $isLocal ? 'This PC is never blocked while you build and test.' : 'While you are logged in you are never blocked.' ?></li>
        <li>Store keys (Shopify, Delhivery, WooCommerce) are stored encrypted and changing or removing one asks for your password again.</li>
        <li>Store webhooks must carry a valid signature. Repeated forgeries block the sender.</li>
        <li><?= $lockedTo ? 'Address lock is ON: only ' . e(implode(', ', $lockedTo)) . ' can open the app.' : 'Address lock is off. To let only your own address in, add <code>ADMIN_ALLOW_IPS=your.ip.here</code> to <code>.env</code>.' ?></li>
    </ul>
</div></div>

<div class="card mb-3"><div class="card-body">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h2 class="h6 mb-0">Blocked addresses</h2>
        <?php if ($jailed): ?>
            <form method="post" action="/security/unblock" data-confirm="Unblock every address?">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="ip" value="all">
                <button class="btn btn-outline-secondary btn-sm">Unblock all</button>
            </form>
        <?php endif; ?>
    </div>
    <?php if (!$jailed): ?>
        <p class="text-muted small mb-0">Nobody is blocked. Quiet is good.</p>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-sm align-middle small mb-0">
            <thead><tr><th>Address</th><th>Why</th><th>Blocked until</th><th class="text-end">Times</th><th class="text-end">Fake errors served</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($jailed as $j): ?>
                <tr>
                    <td><code><?= e($j['ip']) ?></code></td>
                    <td><?= e($j['reason']) ?></td>
                    <td class="text-nowrap"><?= e($j['blocked_until']) ?></td>
                    <td class="text-end"><?= (int) $j['times_blocked'] ?></td>
                    <td class="text-end"><?= number_format((int) $j['requests_since']) ?></td>
                    <td class="text-end">
                        <form method="post" action="/security/unblock" class="d-inline">
                            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="ip" value="<?= e($j['ip']) ?>">
                            <button class="btn btn-outline-secondary btn-sm">Unblock</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
    <hr>
    <form method="post" action="/security/block" class="row g-2 align-items-end">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <div class="col-sm-5"><label class="form-label small mb-1" for="blockIp">Block an address by hand</label><input id="blockIp" name="ip" class="form-control form-control-sm" placeholder="203.0.113.7" required></div>
        <div class="col-sm-3"><label class="form-label small mb-1" for="blockHours">For (hours)</label><input id="blockHours" type="number" name="hours" class="form-control form-control-sm" value="24" min="1" max="720"></div>
        <div class="col-sm-4"><button class="btn btn-outline-danger btn-sm">Block</button></div>
    </form>
</div></div>

<div class="card"><div class="card-body">
    <h2 class="h6 mb-2">What was tried (latest 100)</h2>
    <?php if (!$events): ?>
        <p class="text-muted small mb-0">Nothing yet.</p>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-sm align-middle small mb-0">
            <thead><tr><th>Time</th><th>Address</th><th>Type</th><th>What it did</th><th>Result</th></tr></thead>
            <tbody>
            <?php foreach ($events as $ev): [$label, $color] = $kindLabel[$ev['kind']] ?? [$ev['kind'], 'secondary']; ?>
                <tr>
                    <td class="text-nowrap"><?= e($ev['created_at']) ?></td>
                    <td><code><?= e($ev['ip']) ?></code></td>
                    <td><span class="badge text-bg-<?= $color ?>"><?= e($label) ?></span></td>
                    <td class="text-break"><?= e((string) $ev['detail']) ?></td>
                    <td><?= $ev['blocked'] ? '<span class="badge text-bg-dark">Blocked</span>' : 'Warned' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div></div>
