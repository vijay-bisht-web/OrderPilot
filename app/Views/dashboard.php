<?php
$hour     = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$first    = explode(' ', trim((string) ($_SESSION['admin_name'] ?? '')))[0] ?: 'there';

// [label, value, link, icon, tone, money?, needs attention when above zero?]
$cards = [
    ['Total orders',                $stats['total_orders'],     '/orders',                    'bag',     '',          false, false],
    ['Revenue (after refunds)',     $stats['revenue'],          '/reports',                   'rupee',   'money wide',     true,  false],
    ['Pending dispatch',            $stats['pending_dispatch'], '/orders?status=pending',     'package', '',          false, true],
    ['Failed deliveries to handle', $stats['ndrOpen'],          '/ndr',                       'alert',   '',          false, true],
    ['In transit',                  $stats['inTransit'],        '/shipments?filter=transit',  'truck',   '',          false, false],
    ['Delivered',                   $stats['delivered'],        '/orders?status=delivered',   'check',   'good',      false, false],
    ['COD waiting from Delhivery',  $stats['codDue'],           '/payments',                  'wallet',  'money',     true,  false],
    ['Refunds to send',             $stats['refundsDue'],       '/returns',                   'undo',    '',          true,  true],
    ['RTO parcels coming back',     $stats['rtoMoving'],        '/rto',                       'return',  '',          false, false],
    ['Returned',                    $stats['returned'],         '/orders?status=returned',    'undo',    'bad',       false, false],
    ['Cancelled',                   $stats['cancelled'],        '/orders?status=cancelled',   'x',       'bad',       false, false],
    ['Low stock variants',          $stats['stock']['low_n'],   '/inventory?status=low',      'alert',   '',          false, true],
    ['Out of stock variants',       $stats['stock']['out_n'],   '/inventory?status=out',      'x',       'bad',       false, true],
    ['Units in stock',              $stats['stock']['units'],   '/inventory',                 'warehouse', '',        false, false],
    ['Stock value',                 $stats['stock']['value'],   '/inventory?sort=value',      'rupee',   'money',     true,  false],
];
?>
<div class="page-head">
    <div>
        <span class="pill"><i class="pulse"></i> Live overview</span>
        <h1 class="h4"><?= e($greeting) ?>, <span class="serif"><?= e($first) ?></span></h1>
        <div class="sub">Here is what is happening with your orders.</div>
    </div>
</div>

<div class="stat-grid">
    <?php foreach ($cards as [$label, $value, $link, $iconName, $tone, $isMoney, $watch]): ?>
        <?php $attention = $watch && (float) $value > 0; ?>
        <a class="card stat lift <?= $tone ?> <?= $attention ? 'attention' : '' ?>" href="<?= e($link) ?>">
            <div class="stat-top">
                <span class="stat-icon"><?= icon($iconName, 20) ?></span>
                <span class="stat-go"><?= icon('arrow', 18) ?></span>
            </div>
            <div class="stat-label"><?= e($label) ?></div>
            <div class="stat-value" data-count="<?= (float) $value ?>" <?= $isMoney ? 'data-money' : '' ?>><?= $isMoney ? e(money($value)) : e((string) $value) ?></div>
        </a>
    <?php endforeach; ?>
</div>

<div class="row g-3">
    <div class="col-lg-8"><div class="card h-100"><div class="card-body"><h2 class="h6">Last 30 days</h2><div class="chart-box"><canvas id="chartDays" height="120"></canvas></div></div></div></div>
    <div class="col-lg-4"><div class="card h-100"><div class="card-body"><h2 class="h6">Orders by status</h2><div class="chart-box round"><canvas id="chartStatus"></canvas></div></div></div></div>
    <div class="col-lg-6"><div class="card h-100"><div class="card-body"><h2 class="h6">Top states</h2><div class="chart-box"><canvas id="chartState" height="150"></canvas></div></div></div></div>
    <div class="col-lg-6"><div class="card h-100"><div class="card-body"><h2 class="h6">COD vs prepaid</h2><div class="chart-box round"><canvas id="chartPayment"></canvas></div></div></div></div>
</div>

<script src="<?= asset('vendor/chartjs/chart.umd.js') ?>"></script>
<script nonce="<?= nonce() ?>">
const data = <?= json_encode($charts, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const palette = ['#0a7391', '#17b3a3', '#f2a33a', '#e2605a', '#7a6ee0', '#5ab0e8', '#9aa8b6', '#2f8f5b'];
// Chart text, grid lines and the gap between doughnut slices follow the light/dark theme
function themeColours() {
    const dark = document.documentElement.getAttribute('data-theme') === 'dark';
    return dark
        ? { ink: '#9fb0c3', grid: 'rgba(255, 255, 255, 0.09)', edge: '#18232f' }
        : { ink: '#5a6b7e', grid: 'rgba(15, 34, 54, 0.07)', edge: '#ffffff' };
}
let colours = themeColours();
const ink = colours.ink, grid = colours.grid;

Chart.defaults.font.family = 'Inter, "Segoe UI", system-ui, sans-serif';
Chart.defaults.font.size = 12;
Chart.defaults.color = ink;
Chart.defaults.animation = { duration: 700, easing: 'easeOutQuart' };
Chart.defaults.plugins.legend.labels.usePointStyle = true;
Chart.defaults.plugins.legend.labels.boxWidth = 8;
Chart.defaults.plugins.legend.labels.padding = 16;
Chart.defaults.plugins.tooltip.backgroundColor = 'rgba(15, 34, 54, 0.92)';
Chart.defaults.plugins.tooltip.padding = 10;
Chart.defaults.plugins.tooltip.cornerRadius = 10;
Chart.defaults.plugins.tooltip.boxPadding = 4;
if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) { Chart.defaults.animation = false; }

// Draw the charts when they scroll into view, so the animation is seen, not wasted off-screen
function onVisible(canvasId, draw) {
    const el = document.getElementById(canvasId);
    if (!('IntersectionObserver' in window)) { draw(el); return; }
    const watcher = new IntersectionObserver((entries) => {
        if (entries.some(entry => entry.isIntersecting)) { watcher.disconnect(); draw(el); }
    }, { rootMargin: '0px 0px -8% 0px' });
    watcher.observe(el);
}

onVisible('chartDays', (el) => {
    const g = el.getContext('2d').createLinearGradient(0, 0, 0, 260);
    g.addColorStop(0, 'rgba(10, 115, 145, 0.85)');
    g.addColorStop(1, 'rgba(10, 115, 145, 0.25)');
    new Chart(el, {
        data: {
            labels: data.days,
            datasets: [
                { type: 'bar', label: 'Orders', data: data.orders, backgroundColor: g, borderRadius: 6, borderSkipped: false, yAxisID: 'y', maxBarThickness: 22 },
                { type: 'line', label: 'Revenue (\u20B9)', data: data.revenue, borderColor: '#f2a33a', backgroundColor: '#f2a33a', borderWidth: 2.5, tension: 0.35, pointRadius: 0, pointHoverRadius: 5, yAxisID: 'y1' }
            ]
        },
        options: {
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: { grid: { display: false }, border: { display: false }, ticks: { maxTicksLimit: 8 } },
                y: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { precision: 0 } },
                y1: { beginAtZero: true, position: 'right', grid: { drawOnChartArea: false }, border: { display: false } }
            }
        }
    });
});

onVisible('chartStatus', (el) => new Chart(el, {
    type: 'doughnut',
    data: { labels: data.statusLabels, datasets: [{ data: data.statusValues, backgroundColor: palette, borderColor: colours.edge, borderWidth: 3, hoverOffset: 6 }] },
    options: { cutout: '66%', plugins: { legend: { position: 'bottom' } } }
}));

onVisible('chartState', (el) => new Chart(el, {
    type: 'bar',
    data: { labels: data.stateLabels, datasets: [{ label: 'Orders', data: data.stateValues, backgroundColor: '#0a7391', borderRadius: 6, borderSkipped: false, maxBarThickness: 18 }] },
    options: { indexAxis: 'y', plugins: { legend: { display: false } }, scales: { x: { grid: { color: grid }, border: { display: false }, ticks: { precision: 0 } }, y: { grid: { display: false }, border: { display: false } } } }
}));

onVisible('chartPayment', (el) => new Chart(el, {
    type: 'doughnut',
    data: { labels: data.paymentLabels, datasets: [{ data: data.paymentValues, backgroundColor: ['#0a7391', '#f2a33a', '#7a6ee0'], borderColor: colours.edge, borderWidth: 3, hoverOffset: 6 }] },
    options: { cutout: '66%', plugins: { legend: { position: 'bottom' } } }
}));

window.addEventListener('themechange', () => {
    colours = themeColours();
    Chart.defaults.color = colours.ink;
    Object.values(Chart.instances).forEach((chart) => {
        chart.options.color = colours.ink;
        Object.values(chart.options.scales || {}).forEach((scale) => {
            if (scale.grid && scale.grid.display !== false && scale.grid.drawOnChartArea !== false) { scale.grid.color = colours.grid; }
        });
        if (chart.config.type === 'doughnut') { chart.data.datasets.forEach((set) => { set.borderColor = colours.edge; }); }
        chart.update('none');
    });
});
</script>
