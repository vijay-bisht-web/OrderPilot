<h1 class="h4 mb-4">Dashboard</h1>

<?php
$cards = [
    'Total orders'     => $stats['total_orders'],
    'Revenue'          => '₹' . number_format($stats['revenue'], 2),
    'Pending dispatch' => $stats['pending_dispatch'],
    'Delivered'        => $stats['delivered'],
    'Cancelled'        => $stats['cancelled'],
];
?>

<div class="row g-3">
    <?php foreach ($cards as $label => $value): ?>
        <div class="col-sm-6 col-lg-4">
            <div class="card shadow-sm">
                <div class="card-body">
                    <div class="text-muted"><?= $label ?></div>
                    <div class="fs-3 fw-bold"><?= $value ?></div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>