<?php [, $c1, $c2, $c3, $c4, $c5, $c6] = Palettes::ALL[$theme]; ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($company . ' - ' . $title) ?></title>
<style>
    * { box-sizing: border-box; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    body { margin: 0; font-family: "Segoe UI", system-ui, sans-serif; color: <?= $c1 ?>; background: <?= $c6 ?>; }
    header { padding: 40px 32px; color: #fff; background: linear-gradient(135deg, <?= $c1 ?>, <?= $c3 ?>); }
    header p { margin: 0 0 4px; letter-spacing: .25em; text-transform: uppercase; font-size: 12px; color: <?= $c5 ?>; }
    header h1 { margin: 0; font-size: 34px; }
    main { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; padding: 24px; }
    article { background: #fff; border-radius: 16px; overflow: hidden; break-inside: avoid; border: 1px solid <?= $c5 ?>; }
    article img, .none { width: 100%; aspect-ratio: 1; object-fit: contain; background: #fff; display: grid; place-items: center; color: <?= $c3 ?>; }
    .body { padding: 12px 14px; border-top: 1px solid <?= $c6 ?>; }
    h2 { margin: 0 0 4px; font-size: 15px; }
    .price { font-weight: 700; font-size: 17px; color: <?= $c3 ?>; }
    small { display: block; color: #555; margin-top: 4px; overflow-wrap: anywhere; }
    .bar { position: fixed; right: 16px; bottom: 16px; }
    button { border: 0; border-radius: 99px; padding: 14px 22px; font-weight: 650; color: #fff; background: <?= $c3 ?>; box-shadow: 0 10px 24px rgba(0,0,0,.25); cursor: pointer; }
    @media (max-width: 700px) { main { grid-template-columns: repeat(2, minmax(0, 1fr)); padding: 12px; } }
    @media print { .bar { display: none; } @page { margin: 8mm; } main { padding: 12px 0; } }
</style>
</head>
<body>
<header><p><?= e($company) ?></p><h1><?= e($title) ?></h1></header>
<main>
<?php foreach ($products as $p): ?>
    <?php
    $list = $variants[$p['id']] ?? [];
    $amounts = array_map(fn ($v) => (float) $v['price'], $list);
    $options = array_unique(array_filter(array_map(fn ($v) => trim($v['size'] . ' ' . $v['colour']), $list)));
    ?>
    <article>
        <?= $p['image_url'] ? '<img src="' . e($p['image_url']) . '" alt="">' : '<div class="none">No picture</div>' ?>
        <div class="body">
            <h2><?= e($p['name']) ?></h2>
            <?php if ($prices && $amounts): ?><div class="price">₹<?= number_format(min($amounts), 2) ?><?= max($amounts) > min($amounts) ? ' – ₹' . number_format(max($amounts), 2) : '' ?></div><?php endif; ?>
            <?php if ($options): ?><small>Options: <?= e(implode(', ', $options)) ?></small><?php endif; ?>
            <?php if ($list): ?><small>SKU: <?= e(implode(', ', array_column($list, 'sku'))) ?></small><?php endif; ?>
        </div>
    </article>
<?php endforeach; ?>
</main>
<div class="bar"><button type="button" id="print">Print / Save as PDF</button></div>
<script nonce="<?= e(nonce()) ?>">document.getElementById('print').addEventListener('click', function () { window.print(); });</script>
</body>
</html>
