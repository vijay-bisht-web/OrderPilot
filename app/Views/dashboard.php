<?php
$hour     = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$initial  = strtoupper(mb_substr((string) ($_SESSION['admin_name'] ?? 'A'), 0, 1));
?>
<link href="<?= asset('css/dashboard.css') ?>" rel="stylesheet">

<div class="dash" id="dash">
    <!-- Top bar: search, date range, brand, notifications, profile -->
    <div class="dash-bar">
        <div class="dash-search" role="search">
            <?= icon('search', 18) ?>
            <input type="search" id="dashSearch" placeholder="Search orders, AWB, customer or phone…" aria-label="Search orders" autocomplete="off">
            <kbd>Ctrl K</kbd>
        </div>

        <div class="dash-tools">
            <div class="dpop" id="rangeBox">
                <button type="button" class="dtool" id="rangeBtn" aria-haspopup="true" aria-expanded="false">
                    <?= icon('calendar', 16) ?><span id="rangeLabel">Last 30 days</span><?= icon('chevron', 12) ?>
                </button>
                <div class="dmenu" id="rangeMenu" role="menu">
                    <?php foreach (DashboardService::PRESETS as $key => $label): if ($key === 'custom') { continue; } ?>
                        <button type="button" class="ditem" data-range="<?= e($key) ?>"><?= e($label) ?></button>
                    <?php endforeach; ?>
                    <div class="dcustom">
                        <label>From <input type="date" name="from"></label>
                        <label>To <input type="date" name="to"></label>
                        <button type="button" class="btn btn-primary btn-sm" id="rangeApply">Apply</button>
                    </div>
                </div>
            </div>

            <select class="dtool dselect" id="brandSel" aria-label="Brand or store"></select>

            <div class="dpop" id="bellBox">
                <button type="button" class="dtool dicon" id="bellBtn" aria-label="Alerts" aria-haspopup="true" aria-expanded="false">
                    <?= icon('alert', 18) ?><span class="dbadge" id="bellCount" hidden>0</span>
                </button>
                <div class="dmenu dmenu-right" id="bellMenu" role="menu"></div>
            </div>

            <a class="davatar" href="/account" title="Account and security" aria-label="Account"><?= e($initial) ?></a>
        </div>
    </div>

    <div class="dash-hello">
        <div>
            <h1 class="h4"><?= e($greeting) ?>, <span class="serif"><?= e($first) ?></span></h1>
            <div class="sub" id="rangeNote">Here is what is happening with your store.</div>
        </div>
        <div class="dash-sync" id="syncBox">
            <span class="dot"></span><span id="syncText">Last synced: …</span>
            <button type="button" class="dtool dicon" id="refreshBtn" aria-label="Refresh figures" title="Refresh figures"><?= icon('refresh', 16) ?></button>
        </div>
    </div>

    <section class="dkpis" id="kpis" aria-label="Key figures"></section>

    <div class="dgrid">
        <article class="card dcard span-8">
            <div class="dhead">
                <div><h2>Revenue performance</h2><div class="dbig" id="revBig"></div></div>
                <div class="dctl">
                    <div class="dseg" id="revMetric" role="tablist"><button type="button" class="on" data-m="revenue">Revenue</button><button type="button" data-m="orders">Orders</button></div>
                    <div class="dseg" id="groupSeg" role="tablist"><button type="button" data-g="day">Day</button><button type="button" data-g="week">Week</button><button type="button" data-g="month">Month</button></div>
                    <label class="dcheck"><input type="checkbox" id="cmpOn" checked> Compare</label>
                </div>
            </div>
            <div class="dchart tall"><canvas id="cRevenue"></canvas></div>
        </article>

        <article class="card dcard span-4">
            <div class="dhead"><div><h2>Order volume</h2><div class="dbig" id="volBig"></div></div></div>
            <div class="dchart tall"><canvas id="cVolume"></canvas></div>
        </article>

        <article class="card dcard span-5">
            <div class="dhead"><div><h2>Shipment status</h2><div class="dnote">Parcels with activity in this period. Click a slice to open them.</div></div></div>
            <div class="dship">
                <div class="dchart round"><canvas id="cShip"></canvas></div>
                <ul class="dlegend" id="shipLegend"></ul>
            </div>
            <div class="dnote">Pending dispatch counts every order still waiting, whatever its date.</div>
        </article>

        <article class="card dcard span-7">
            <div class="dhead"><div><h2>Inventory</h2><div class="dnote" id="invNote"></div></div><a class="dlink" href="/inventory">Open inventory</a></div>
            <div class="dmini" id="invMini"></div>
            <div class="dsplit">
                <div><h3>Stock movement</h3><div class="dchart short"><canvas id="cStock"></canvas></div></div>
                <div><h3>Needs restocking</h3><ul class="dlist" id="invWatch"></ul></div>
            </div>
        </article>

        <article class="card dcard span-6">
            <div class="dhead"><div><h2>Financial overview</h2><div class="dnote">Only amounts recorded in OrderPilot.</div></div><a class="dlink" href="/payments">Open payments</a></div>
            <ul class="drows" id="finRows"></ul>
            <h3>COD remitted by Delhivery</h3>
            <div class="dchart short"><canvas id="cCod"></canvas></div>
            <div class="drecon" id="finRecon"></div>
            <div class="dnote">Courier charges and RTO charges are not stored yet, so they are not shown. They need Delhivery's billing data imported first.</div>
        </article>

        <article class="card dcard span-6">
            <div class="dhead"><div><h2>Top selling products</h2><div class="dnote">By units sold in this period.</div></div><a class="dlink" href="/reports">Open reports</a></div>
            <ul class="dtop" id="topList"></ul>
        </article>

        <article class="card dcard span-6">
            <div class="dhead"><div><h2>Top states</h2><div class="dnote">Where orders are coming from in this period.</div></div></div>
            <ul class="dtop" id="stateList"></ul>
        </article>

        <article class="card dcard span-6">
            <div class="dhead"><div><h2>Top RTO states</h2><div class="dnote">Where most parcels come back from. The % is RTO out of that state's orders.</div></div></div>
            <ul class="dtop" id="rtoList"></ul>
        </article>

        <article class="card dcard span-12">
            <div class="dhead">
                <div><h2>Recent activity</h2></div>
                <div class="dseg" id="actFilter" role="tablist">
                    <button type="button" class="on" data-t="all">All</button><button type="button" data-t="order">Orders</button><button type="button" data-t="shipment">Shipments</button>
                    <button type="button" data-t="failed">Failed</button><button type="button" data-t="stock">Stock</button><button type="button" data-t="payment">Payments</button>
                </div>
            </div>
            <ul class="dact" id="actList"></ul>
        </article>
    </div>
</div>

<script type="application/json" id="dashData"><?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?></script>
<script src="<?= asset('vendor/chartjs/chart.umd.js') ?>"></script>
<script src="<?= asset('js/dashboard.js') ?>"></script>
