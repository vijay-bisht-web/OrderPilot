<h1 class="h4 mb-4">Dashboard</h1>

<?php
$cards = [
    ['Total orders', $stats['total_orders'], null],
    ['Revenue (after refunds)', money($stats['revenue']), null],
    ['Pending dispatch', $stats['pending_dispatch'], '/orders?status=pending'],
    ['In transit', $stats['inTransit'], '/shipments?filter=transit'],
    ['Delivered', $stats['delivered'], '/orders?status=delivered'],
    ['Cancelled', $stats['cancelled'], '/orders?status=cancelled'],
    ['Returned', $stats['returned'], '/orders?status=returned'],
    ['Failed deliveries to handle', $stats['ndrOpen'], '/ndr'],
    ['RTO parcels coming back', $stats['rtoMoving'], '/rto'],
    ['COD waiting from Delhivery', money($stats['codDue']), '/payments'],
    ['Refunds to send', money($stats['refundsDue']), '/returns'],
];
?>
<div class="row g-3 mb-4">
    <?php foreach ($cards as [$label, $value, $link]): ?>
        <div class="col-sm-6 col-lg-3">
            <div class="card shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small"><?= e($label) ?></div>
                    <div class="fs-4 fw-bold"><?= $link ? '<a class="text-decoration-none" href="' . e($link) . '">' . e((string) $value) . '</a>' : e((string) $value) ?></div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="row g-3">
    <div class="col-lg-8"><div class="card"><div class="card-body"><h2 class="h6">Last 30 days</h2><canvas id="chartDays" height="110"></canvas></div></div></div>
    <div class="col-lg-4"><div class="card"><div class="card-body"><h2 class="h6">Orders by status</h2><canvas id="chartStatus"></canvas></div></div></div>
    <div class="col-lg-6"><div class="card"><div class="card-body"><h2 class="h6">Top states</h2><canvas id="chartState" height="140"></canvas></div></div></div>
    <div class="col-lg-6"><div class="card"><div class="card-body"><h2 class="h6">COD vs prepaid</h2><canvas id="chartPayment" height="140"></canvas></div></div></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
const data = <?= json_encode($charts, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const colours = ['#0d6efd', '#198754', '#ffc107', '#dc3545', '#6f42c1', '#0dcaf0', '#fd7e14', '#6c757d'];

new Chart(document.getElementById('chartDays'), {
    data: {
        labels: data.days,
        datasets: [
            { type: 'bar', label: 'Orders', data: data.orders, backgroundColor: '#0d6efd55', yAxisID: 'y' },
            { type: 'line', label: 'Revenue (₹)', data: data.revenue, borderColor: '#198754', tension: 0.3, yAxisID: 'y1' }
        ]
    },
    options: { scales: { y: { beginAtZero: true, ticks: { precision: 0 } }, y1: { beginAtZero: true, position: 'right', grid: { drawOnChartArea: false } } } }
});
new Chart(document.getElementById('chartStatus'), { type: 'doughnut', data: { labels: data.statusLabels, datasets: [{ data: data.statusValues, backgroundColor: colours }] } });
new Chart(document.getElementById('chartState'), { type: 'bar', data: { labels: data.stateLabels, datasets: [{ label: 'Orders', data: data.stateValues, backgroundColor: '#0d6efd' }] }, options: { indexAxis: 'y', plugins: { legend: { display: false } } } });
new Chart(document.getElementById('chartPayment'), { type: 'pie', data: { labels: data.paymentLabels, datasets: [{ data: data.paymentValues, backgroundColor: colours }] } });
</script>
