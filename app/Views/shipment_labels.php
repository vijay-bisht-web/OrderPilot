<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Shipping labels</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 0; }
        .label { width: 100mm; min-height: 148mm; border: 1px solid #000; box-sizing: border-box; padding: 4mm; margin: 4mm auto; page-break-after: always; font-size: 12px; }
        .label h2 { font-size: 15px; margin: 0 0 4px; }
        .row { border-top: 1px dashed #666; margin-top: 6px; padding-top: 6px; }
        .cod { font-size: 18px; font-weight: bold; border: 2px solid #000; padding: 4px; text-align: center; margin-top: 6px; }
        svg { width: 100%; height: 70px; }
        @media print { .label { margin: 0; border: none; } .noprint { display: none; } @page { size: 100mm 150mm; margin: 0; } }
    </style>
</head>
<body>
    <p class="noprint" style="text-align:center"><button data-print>Print</button></p>
    <?php foreach ($labels as $l): ?>
        <div class="label">
            <h2>Delhivery</h2>
            <svg class="barcode" data-awb="<?= e($l['awb_number']) ?>"></svg>
            <div style="text-align:center"><?= e($l['awb_number']) ?></div>
            <div class="cod"><?= $l['payment_method'] === 'cod' ? 'COD: ₹' . number_format((float) $l['total'], 2) : 'PREPAID' ?></div>
            <div class="row">
                <strong>Ship to:</strong><br>
                <?= e($l['shipping_name']) ?>, <?= e($l['shipping_phone']) ?><br>
                <?= e($l['shipping_address']) ?><br>
                <?= e($l['shipping_city']) ?>, <?= e($l['shipping_state']) ?> - <strong><?= e($l['shipping_pincode']) ?></strong>
            </div>
            <div class="row">
                Order: <strong><?= e($l['order_number']) ?></strong>  Weight: <?= (int) $l['weight_grams'] ?> g<br>
                <?php foreach ($l['items'] as $item): ?>
                    <?= e($item['product_name']) ?> (<?= e($item['sku']) ?>) x <?= (int) $item['quantity'] ?><br>
                <?php endforeach; ?>
            </div>
            <div class="row">
                <strong>Return / sender:</strong> <?= e($seller) ?><br><?= e($returnTo) ?>
            </div>
        </div>
    <?php endforeach; ?>
    <script src="<?= asset('vendor/jsbarcode/JsBarcode.all.min.js') ?>"></script>
    <script nonce="<?= nonce() ?>">
        document.querySelectorAll('.barcode').forEach(svg => {
            JsBarcode(svg, svg.dataset.awb, { format: 'CODE128', displayValue: false, height: 60, margin: 0 });
        });
    
        document.addEventListener('click', function (e) { if (e.target.closest('[data-print]')) { window.print(); } });
    </script>
</body>
</html>
