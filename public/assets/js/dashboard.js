/* Dashboard: draws every card and chart from the figures the server sends, and asks for new ones when the filters change. */
(function () {
    'use strict';

    var dataEl = document.getElementById('dashData');
    if (!dataEl || typeof Chart === 'undefined') { return; }

    var data = JSON.parse(dataEl.textContent);
    var $ = function (id) { return document.getElementById(id); };
    var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // ---- small helpers -------------------------------------------------------------------------
    function esc(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    var inr0 = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 0 });
    var inr2 = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', minimumFractionDigits: 2, maximumFractionDigits: 2 });
    var num = new Intl.NumberFormat('en-IN');
    function compact(v) {
        var a = Math.abs(v), s = v < 0 ? '-' : '';
        if (a >= 1e7) { return s + '\u20B9' + (a / 1e7).toFixed(a >= 1e8 ? 0 : 1).replace(/\.0$/, '') + 'Cr'; }
        if (a >= 1e5) { return s + '\u20B9' + (a / 1e5).toFixed(a >= 1e6 ? 0 : 1).replace(/\.0$/, '') + 'L'; }
        if (a >= 1e3) { return s + '\u20B9' + (a / 1e3).toFixed(a >= 1e4 ? 0 : 1).replace(/\.0$/, '') + 'K'; }
        return s + '\u20B9' + a;
    }
    function shortDate(iso) {
        var d = new Date(iso + 'T00:00:00');
        return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short' }) + ' ' + d.getFullYear();
    }
    function colours() {
        var cs = getComputedStyle(document.documentElement);
        function v(name, fallback) { return (cs.getPropertyValue(name) || '').trim() || fallback; }
        return { ink: v('--ink', '#062C30'), muted: v('--muted', '#46686a'), line: v('--line', 'rgba(0,0,0,.1)'),
                 accent: v('--accent', '#0B6B6E'), ok: v('--ok', '#0e7d56'), warn: v('--warn', '#a8530a'), bad: v('--bad', '#b3261e'), violet: '#7a6ee0' };
    }
    function alpha(colour, a) {
        var m = /^#([0-9a-f]{6})$/i.exec(colour);
        if (!m) { return colour; }
        var n = parseInt(m[1], 16);
        return 'rgba(' + (n >> 16) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
    }
    function sum(list) { return (list || []).reduce(function (t, v) { return t + (Number(v) || 0); }, 0); }

    var C = colours();
    Chart.defaults.font.family = 'Inter, "Segoe UI", system-ui, sans-serif';
    Chart.defaults.font.size = 12;
    // Change the existing animation settings; replacing the whole object breaks Chart.js's animation loop
    if (reduce) { Chart.defaults.animation = false; } else { Chart.defaults.animation.duration = 700; Chart.defaults.animation.easing = 'easeOutQuart'; }
    Chart.defaults.plugins.legend.labels.usePointStyle = true;
    Chart.defaults.plugins.legend.labels.boxWidth = 8;
    Chart.defaults.plugins.legend.labels.boxHeight = 8;
    Chart.defaults.plugins.tooltip.padding = 10;
    Chart.defaults.plugins.tooltip.cornerRadius = 10;
    Chart.defaults.plugins.tooltip.backgroundColor = 'rgba(6, 28, 40, 0.94)';

    // One chart per canvas: created once, then updated in place when new figures arrive
    function draw(id, build) {
        var canvas = $(id);
        var existing = Chart.getChart(canvas);
        if (existing) { existing.destroy(); }
        return new Chart(canvas, build());
    }

    function countUp(el, to, format) {
        if (reduce || !isFinite(to)) { el.textContent = format(to); return; }
        var start = performance.now(), length = 650;
        (function step(now) {
            var t = Math.min(1, (now - start) / length), eased = 1 - Math.pow(1 - t, 3);
            el.textContent = format(to * eased);
            if (t < 1) { requestAnimationFrame(step); }
        })(start);
    }

    function delta(now, before) {
        if (before == null) { return ''; }
        if (before === 0) { return now > 0 ? '<span class="ddelta up">New</span>' : ''; }
        var pct = (now - before) / before * 100;
        if (Math.abs(pct) < 0.05) { return '<span class="ddelta">No change</span>'; }
        return '<span class="ddelta ' + (pct > 0 ? 'up' : 'down') + '">' + (pct > 0 ? '\u2191 ' : '\u2193 ') + Math.abs(pct).toFixed(Math.abs(pct) >= 100 ? 0 : 1) + '%</span>';
    }

    // ---- filters (the address keeps them, so a refresh or a shared link shows the same view) ----
    var q = new URLSearchParams(location.search);
    var state = { range: data.range.preset, from: data.range.from, to: data.range.to, brand: data.range.brand,
                  groupPicked: q.has('group'), group: data.range.group, metric: 'revenue', compare: true, act: 'all' };
    var controller = null, ticket = 0;

    function query() {
        var p = new URLSearchParams();
        p.set('range', state.range);
        if (state.range === 'custom') { p.set('from', state.from); p.set('to', state.to); }
        if (state.groupPicked) { p.set('group', state.group); }
        if (state.brand) { p.set('brand', state.brand); }
        return p.toString();
    }

    function load() {
        if (controller) { controller.abort(); }
        controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
        var mine = ++ticket, qs = query();
        $('dash').classList.add('loading');
        fetch('/dashboard/data?' + qs, { credentials: 'same-origin', signal: controller ? controller.signal : undefined,
                                         headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' } })
            .then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); })
            .then(function (json) {
                if (mine !== ticket) { return; }
                data = json;
                state.group = data.range.group; state.from = data.range.from; state.to = data.range.to;
                history.replaceState(null, '', '/?' + qs);
                render();
                $('dash').classList.remove('loading');
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') { return; }
                $('dash').classList.remove('loading');
                $('syncText').textContent = 'Could not refresh. Check your connection and try again.';
            });
    }

    // ---- top bar -------------------------------------------------------------------------------
    function closeMenus() {
        ['rangeBox', 'bellBox'].forEach(function (id) {
            $(id).classList.remove('open');
            $(id).querySelector('button').setAttribute('aria-expanded', 'false');
        });
    }
    function toggleMenu(id) {
        var box = $(id), was = box.classList.contains('open');
        closeMenus();
        if (!was) { box.classList.add('open'); box.querySelector('button').setAttribute('aria-expanded', 'true'); }
    }
    $('rangeBtn').addEventListener('click', function (e) { e.stopPropagation(); toggleMenu('rangeBox'); });
    $('bellBtn').addEventListener('click', function (e) { e.stopPropagation(); toggleMenu('bellBox'); });
    document.addEventListener('click', function (e) { if (!e.target.closest('.dpop')) { closeMenus(); } });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { closeMenus(); }
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); $('dashSearch').focus(); }
    });

    $('rangeMenu').addEventListener('click', function (e) {
        var b = e.target.closest('[data-range]');
        if (!b) { return; }
        state.range = b.getAttribute('data-range');
        closeMenus();
        load();
    });
    $('rangeApply').addEventListener('click', function () {
        var f = $('rangeMenu').querySelector('.dp-value[name="from"]'), t = $('rangeMenu').querySelector('.dp-value[name="to"]');
        if (!f || !t || !f.value || !t.value) { $('rangeNote').textContent = 'Pick both a start and an end date first.'; return; }
        state.range = 'custom'; state.from = f.value; state.to = t.value;
        closeMenus();
        load();
    });
    $('brandSel').addEventListener('change', function () { state.brand = parseInt(this.value, 10) || 0; load(); });
    $('refreshBtn').addEventListener('click', load);
    $('dashSearch').addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && this.value.trim() !== '') { location.href = '/orders?q=' + encodeURIComponent(this.value.trim()); }
    });

    function renderBar() {
        var r = data.range;
        $('rangeLabel').textContent = r.preset === 'custom' ? shortDate(r.from) + ' \u2013 ' + shortDate(r.to) : r.label;
        Array.prototype.forEach.call($('rangeMenu').querySelectorAll('[data-range]'), function (b) {
            b.classList.toggle('on', b.getAttribute('data-range') === r.preset);
        });
        $('brandSel').innerHTML = data.brands.map(function (b) {
            return '<option value="' + b.id + '"' + (b.id === r.brand ? ' selected' : '') + '>' + esc(b.label) + '</option>';
        }).join('');
        $('brandSel').hidden = data.brands.length < 2;

        var note = shortDate(r.from) + ' \u2013 ' + shortDate(r.to);
        $('rangeNote').textContent = r.prevFrom ? note + ', compared with ' + shortDate(r.prevFrom) + ' \u2013 ' + shortDate(r.prevTo) : note + ' (all time, nothing to compare with)';
        $('syncText').textContent = data.sync.at ? 'Last synced: ' + data.sync.at + ' (' + data.sync.ago + ')' : 'Not synced yet. Connect a store in Settings.';

        var total = data.alerts.reduce(function (t, a) { return t + a.count; }, 0);
        $('bellCount').hidden = total === 0;
        $('bellCount').textContent = total > 99 ? '99+' : total;
        $('bellMenu').innerHTML = '<div class="dmenu-title">Needs your attention</div>' + (data.alerts.length
            ? data.alerts.map(function (a) { return '<a class="ditem ' + esc(a.tone) + '" href="' + esc(a.link) + '"><b>' + num.format(a.count) + '</b> ' + esc(a.text) + '</a>'; }).join('')
            : '<div class="dempty">Nothing needs attention right now.</div>');

        Array.prototype.forEach.call($('groupSeg').querySelectorAll('button'), function (b) {
            b.classList.toggle('on', b.getAttribute('data-g') === r.group);
        });
    }

    // ---- KPI cards -----------------------------------------------------------------------------
    var sparks = [];
    function renderKpis() {
        sparks.forEach(function (c) { c.destroy(); });
        sparks = [];
        var k = data.kpi, r = data.range;
        var span = '?from=' + r.from + '&to=' + r.to;
        var cards = [
            { label: 'Total orders', value: k.orders.value, fmt: function (v) { return num.format(Math.round(v)); }, icon: 'bag', tone: 'blue',
              d: delta(k.orders.value, k.orders.prev), spark: k.orders.spark, link: '/orders' + span, sub: 'Placed in this period' },
            { label: 'Net revenue', value: k.revenue.value, fmt: function (v) { return inr0.format(v); }, icon: 'rupee', tone: 'green',
              d: delta(k.revenue.value, k.revenue.prev), spark: k.revenue.spark, link: '/orders' + span,
              sub: 'After ' + inr0.format(k.revenue.refunds) + ' refunds', title: inr2.format(k.revenue.value) },
            { label: 'Pending dispatch', value: k.pending.value, fmt: function (v) { return num.format(Math.round(v)); }, icon: 'package', tone: 'amber',
              d: '<span class="dlive">Right now</span>', link: '/orders?status=dispatch', sub: 'Orders waiting to ship', watch: k.pending.value > 0 },
            { label: 'COD awaiting remittance', value: k.codDue.value, fmt: function (v) { return inr0.format(v); }, icon: 'wallet', tone: 'violet',
              d: '<span class="dlive">Right now</span>', link: '/payments', sub: num.format(k.codDue.orders) + ' delivered COD orders', title: inr2.format(k.codDue.value) }
        ];
        var box = $('kpis');
        box.innerHTML = cards.map(function (c, i) {
            return '<a class="card dkpi ' + c.tone + (c.watch ? ' watch' : '') + '" href="' + esc(c.link) + '"' + (c.title ? ' title="' + esc(c.title) + '"' : '') + '>'
                 + '<span class="dkicon">' + iconSvg(c.icon) + '</span>'
                 + '<span class="dkbody"><span class="dklabel">' + esc(c.label) + '</span><span class="dkvalue" data-i="' + i + '">' + esc(c.fmt(c.value)) + '</span>'
                 + '<span class="dksub">' + c.d + ' <em>' + esc(c.sub) + '</em></span></span>'
                 + (c.spark ? '<span class="dkspark"><canvas id="sp' + i + '"></canvas></span>' : '') + '</a>';
        }).join('');
        cards.forEach(function (c, i) {
            countUp(box.querySelector('.dkvalue[data-i="' + i + '"]'), c.value, c.fmt);
            if (!c.spark) { return; }
            var col = { blue: C.accent, green: C.ok }[c.tone] || C.accent;
            sparks.push(new Chart($('sp' + i), {
                type: 'line',
                data: { labels: c.spark.map(function (_, n) { return n; }), datasets: [{ data: c.spark, borderColor: col, borderWidth: 2, tension: 0.4, pointRadius: 0, fill: true,
                        backgroundColor: function (ctx) {
                            var a = ctx.chart.chartArea; if (!a) { return 'transparent'; }
                            var g = ctx.chart.ctx.createLinearGradient(0, a.top, 0, a.bottom); g.addColorStop(0, alpha(col, 0.35)); g.addColorStop(1, alpha(col, 0)); return g;
                        } }] },
                options: { responsive: true, maintainAspectRatio: false, events: [], plugins: { legend: { display: false }, tooltip: { enabled: false } },
                           scales: { x: { display: false }, y: { display: false, beginAtZero: true } }, layout: { padding: 2 } }
            }));
        });
    }

    // The icon set lives in PHP; the few the cards need are repeated here as plain paths
    var ICONS = {
        bag: '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
        rupee: '<path d="M6 3h12"/><path d="M6 8h12"/><path d="m6 13 8.5 8"/><path d="M6 13h3a4 4 0 0 0 0-10"/>',
        package: '<path d="m7.5 4.3 9 5.2"/><path d="M21 8a2 2 0 0 0-1-1.7l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.7l7 4a2 2 0 0 0 2 0l7-4a2 2 0 0 0 1-1.7z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
        wallet: '<path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/>'
    };
    function iconSvg(name) {
        return '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICONS[name] || '') + '</svg>';
    }

    // ---- revenue and volume --------------------------------------------------------------------
    function renderRevenue() {
        var s = data.series, isRev = state.metric === 'revenue';
        var now = isRev ? s.revenue : s.orders, before = isRev ? s.prevRevenue : s.prevOrders;
        var total = sum(now), prevTotal = data.range.prevFrom ? sum(before) : null;
        var fmt = isRev ? function (v) { return inr2.format(v); } : function (v) { return num.format(v); };
        $('revBig').innerHTML = esc(isRev ? inr0.format(total) : num.format(total)) + ' ' + delta(total, prevTotal);
        var showPrev = state.compare && data.range.prevFrom && before.some(function (v) { return v != null; });

        draw('cRevenue', function () {
            var sets = [{ label: isRev ? 'Revenue' : 'Orders', data: now, borderColor: C.accent, borderWidth: 2.5, tension: 0.35, pointRadius: now.length > 45 ? 0 : 3,
                          pointHoverRadius: 6, pointBackgroundColor: C.accent, fill: true,
                          backgroundColor: function (ctx) {
                              var a = ctx.chart.chartArea; if (!a) { return 'transparent'; }
                              var g = ctx.chart.ctx.createLinearGradient(0, a.top, 0, a.bottom); g.addColorStop(0, alpha(C.accent, 0.32)); g.addColorStop(1, alpha(C.accent, 0)); return g;
                          } }];
            if (showPrev) {
                sets.push({ label: 'Previous period', data: before, borderColor: C.muted, borderDash: [5, 5], borderWidth: 1.8, tension: 0.35, pointRadius: 0, pointHoverRadius: 4, fill: false });
            }
            return { type: 'line', data: { labels: s.labels, datasets: sets },
                options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                    plugins: { legend: { display: showPrev, labels: { color: C.muted } },
                               tooltip: { callbacks: { label: function (c) { return ' ' + c.dataset.label + ': ' + (c.parsed.y == null ? 'no data' : fmt(c.parsed.y)); } } } },
                    scales: { x: { grid: { display: false }, border: { display: false }, ticks: { color: C.muted, maxTicksLimit: 9 } },
                              y: { beginAtZero: true, grid: { color: C.line }, border: { display: false },
                                   ticks: { color: C.muted, precision: 0, callback: function (v) { return isRev ? compact(v) : v; } } } } } };
        });
    }

    function renderVolume() {
        var s = data.series;
        var other = s.orders.map(function (n, i) { return Math.max(0, n - s.cod[i] - s.prepaid[i]); });
        var total = sum(s.orders);
        $('volBig').innerHTML = esc(num.format(total)) + ' <span class="dnote inline">orders, ' + num.format(sum(s.cod)) + ' COD</span>';
        draw('cVolume', function () {
            return { type: 'bar', data: { labels: s.labels, datasets: [
                        { label: 'Prepaid', data: s.prepaid, backgroundColor: C.accent, borderRadius: 4, borderSkipped: false, maxBarThickness: 26 },
                        { label: 'COD', data: s.cod, backgroundColor: C.violet, borderRadius: 4, borderSkipped: false, maxBarThickness: 26 },
                        { label: 'Cancelled', data: other, backgroundColor: alpha(C.muted, 0.55), borderRadius: 4, borderSkipped: false, maxBarThickness: 26 }] },
                options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                    plugins: { legend: { position: 'bottom', labels: { color: C.muted } } },
                    scales: { x: { stacked: true, grid: { display: false }, border: { display: false }, ticks: { color: C.muted, maxTicksLimit: 7 } },
                              y: { stacked: true, beginAtZero: true, grid: { color: C.line }, border: { display: false }, ticks: { color: C.muted, precision: 0 } } } } };
        });
    }

    // ---- shipments -----------------------------------------------------------------------------
    var SHIP = function () { return { ready: C.muted, pickup: '#4DB6D6', transit: C.accent, out_delivery: '#5b8def', failed: C.bad, delivered: C.ok,
                                      rto: C.warn, rto_done: '#c26ad6', cancelled: alpha(C.muted, 0.5), pending: '#f2a33a' }; };
    function renderShipments() {
        var parts = data.shipments.parts, total = data.shipments.total, pal = SHIP();
        var live = parts.filter(function (p) { return p.value > 0; });
        $('shipLegend').innerHTML = parts.map(function (p) {
            var pct = total ? (p.value / total * 100).toFixed(p.value / total >= 0.1 ? 0 : 1) : 0;
            return '<li><a href="' + esc(p.link) + '"><i style="background:' + (pal[p.key] || C.muted) + '"></i><span>' + esc(p.label) + '</span><b>' + num.format(p.value) + '</b><em>' + pct + '%</em></a></li>';
        }).join('');
        draw('cShip', function () {
            return { type: 'doughnut',
                data: { labels: live.map(function (p) { return p.label; }), datasets: [{ data: live.map(function (p) { return p.value; }),
                        backgroundColor: live.map(function (p) { return pal[p.key] || C.muted; }), borderColor: 'transparent', borderWidth: 0, hoverOffset: 8, spacing: 2 }] },
                options: { responsive: true, maintainAspectRatio: false, cutout: '68%', plugins: { legend: { display: false } },
                    onClick: function (e, els) { if (els.length) { location.href = live[els[0].index].link; } },
                    onHover: function (e, els) { e.native.target.style.cursor = els.length ? 'pointer' : 'default'; } },
                plugins: [{ id: 'centre', afterDraw: function (chart) {
                    var a = chart.chartArea, x = (a.left + a.right) / 2, y = (a.top + a.bottom) / 2, c = chart.ctx;
                    c.save(); c.textAlign = 'center'; c.fillStyle = C.ink; c.font = '700 22px Inter, system-ui, sans-serif'; c.fillText(num.format(total), x, y + 4);
                    c.fillStyle = C.muted; c.font = '12px Inter, system-ui, sans-serif'; c.fillText('Total', x, y + 22); c.restore(); } }] };
        });
    }

    // ---- inventory -----------------------------------------------------------------------------
    function renderInventory() {
        var inv = data.inventory, s = inv.summary;
        $('invNote').textContent = 'Low means ' + s.lowAt + ' units or fewer. Stock is shared by all brands.';
        $('invMini').innerHTML = [
            ['Units in stock', num.format(s.units), '/inventory', ''],
            ['Low stock', num.format(s.low), '/inventory?status=low', s.low ? 'warn' : ''],
            ['Out of stock', num.format(s.out), '/inventory?status=out', s.out ? 'bad' : ''],
            ['Stock value', inr0.format(s.value), '/inventory?sort=value', '', 'At selling price: ' + inr2.format(s.value)]
        ].map(function (m) { return '<a class="dmini-i ' + m[3] + '" href="' + m[2] + '"' + (m[4] ? ' title="' + esc(m[4]) + '"' : '') + '><span>' + m[0] + '</span><b>' + m[1] + '</b></a>'; }).join('');

        $('invWatch').innerHTML = inv.watch.length ? inv.watch.map(function (w) {
            return '<li><a href="' + esc(w.link) + '"><span class="dtxt"><b>' + esc(w.name) + '</b><em>' + esc(w.sku + (w.detail ? ' \u00B7 ' + w.detail : '')) + '</em></span>'
                 + '<span class="dstock ' + (w.stock <= 0 ? 'bad' : 'warn') + '">' + (w.stock <= 0 ? 'Out' : w.stock + ' left') + '</span></a></li>';
        }).join('') : '<li class="dempty">Every variant is above the low-stock level.</li>';

        var m = inv.movement;
        draw('cStock', function () {
            return { type: 'bar', data: { labels: m.labels, datasets: [
                        { label: 'Added', data: m.in, backgroundColor: C.ok, borderRadius: 3, maxBarThickness: 20 },
                        { label: 'Removed', data: m.out.map(function (v) { return -v; }), backgroundColor: C.bad, borderRadius: 3, maxBarThickness: 20 }] },
                options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                    plugins: { legend: { position: 'bottom', labels: { color: C.muted } },
                               tooltip: { callbacks: { label: function (c) { return ' ' + c.dataset.label + ': ' + num.format(Math.abs(c.parsed.y)) + ' units'; } } } },
                    scales: { x: { stacked: true, grid: { display: false }, border: { display: false }, ticks: { color: C.muted, maxTicksLimit: 6 } },
                              y: { stacked: true, grid: { color: C.line }, border: { display: false }, ticks: { color: C.muted, precision: 0, callback: function (v) { return Math.abs(v); } } } } } };
        });
    }

    // ---- finance and top products --------------------------------------------------------------
    function renderFinance() {
        var f = data.finance;
        $('finRows').innerHTML = [
            ['COD awaiting from Delhivery', inr2.format(f.codAwaiting), num.format(f.codAwaitingOrders) + ' delivered orders, right now', '/payments', f.codAwaiting > 0 ? 'warn' : ''],
            ['COD remitted in this period', inr2.format(f.codRemitted), 'From imported remittance reports', '/payments', 'good'],
            ['Refunds still to send', inr2.format(f.refundsDue), num.format(f.refundsDueOrders) + ' orders, right now', '/returns', f.refundsDue > 0 ? 'warn' : ''],
            ['Refunds given in this period', inr2.format(f.refundedInRange), 'Money already sent back', '/returns', '']
        ].map(function (r) { return '<li><a href="' + r[3] + '"><span class="dtxt"><b>' + r[0] + '</b><em>' + r[2] + '</em></span><strong class="' + r[4] + '">' + r[1] + '</strong></a></li>'; }).join('');

        var rc = f.reconciliation, any = rc.matched + rc.mismatch + rc.unknown > 0;
        $('finRecon').innerHTML = any
            ? '<span class="dtag good"><b>' + rc.matched + '</b> matched</span><a class="dtag ' + (rc.mismatch ? 'warn' : '') + '" href="/payments"><b>' + rc.mismatch + '</b> wrong amount</a><a class="dtag ' + (rc.unknown ? 'bad' : '') + '" href="/payments"><b>' + rc.unknown + '</b> unknown AWB</a>'
            : '<span class="dnote">No remittance report was imported in this period.</span>';

        var r = f.remitted;
        draw('cCod', function () {
            return { type: 'line', data: { labels: r.labels, datasets: [{ label: 'COD remitted', data: r.values, borderColor: C.ok, borderWidth: 2.5, tension: 0.35, pointRadius: 0, pointHoverRadius: 5, fill: true,
                        backgroundColor: function (ctx) { var a = ctx.chart.chartArea; if (!a) { return 'transparent'; } var g = ctx.chart.ctx.createLinearGradient(0, a.top, 0, a.bottom); g.addColorStop(0, alpha(C.ok, 0.3)); g.addColorStop(1, alpha(C.ok, 0)); return g; } }] },
                options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                    plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { return ' ' + inr2.format(c.parsed.y); } } } },
                    scales: { x: { grid: { display: false }, border: { display: false }, ticks: { color: C.muted, maxTicksLimit: 6 } },
                              y: { beginAtZero: true, grid: { color: C.line }, border: { display: false }, ticks: { color: C.muted, callback: function (v) { return compact(v); } } } } } };
        });
    }

    function renderTop() {
        var top = data.inventory.top, max = top.reduce(function (m, t) { return Math.max(m, t.qty); }, 1);
        $('topList').innerHTML = top.length ? top.map(function (t, i) {
            return '<li><span class="drank">' + (i + 1) + '</span><span class="dtxt"><b title="' + esc(t.name) + '">' + esc(t.name) + '</b>'
                 + '<span class="dbar"><i style="width:' + Math.max(4, t.qty / max * 100).toFixed(1) + '%"></i></span></span>'
                 + '<span class="dnums"><b>' + num.format(t.qty) + ' units</b><em>' + inr0.format(t.revenue) + '</em></span></li>';
        }).join('') : '<li class="dempty">No sales in this period.</li>';
    }

    // ---- top states and top RTO states --------------------------------------------------------
    function renderStates() {
        var s = data.states, topMax = s.top.reduce(function (m, t) { return Math.max(m, t.orders); }, 1),
            rtoMax = s.rto.reduce(function (m, t) { return Math.max(m, t.rto); }, 1);
        $('stateList').innerHTML = s.top.length ? s.top.map(function (t, i) {
            return '<li><span class="drank">' + (i + 1) + '</span><span class="dtxt"><b title="' + esc(t.state) + '">' + esc(t.state) + '</b>'
                 + '<span class="dbar"><i style="width:' + Math.max(4, t.orders / topMax * 100).toFixed(1) + '%"></i></span></span>'
                 + '<span class="dnums"><b>' + num.format(t.orders) + ' orders</b><em>' + t.share + '% of all</em></span></li>';
        }).join('') : '<li class="dempty">No orders with a state in this period.</li>';
        $('rtoList').innerHTML = s.rto.length ? s.rto.map(function (t, i) {
            return '<li><span class="drank">' + (i + 1) + '</span><span class="dtxt"><b title="' + esc(t.state) + '">' + esc(t.state) + '</b>'
                 + '<span class="dbar bad"><i style="width:' + Math.max(4, t.rto / rtoMax * 100).toFixed(1) + '%"></i></span></span>'
                 + '<span class="dnums"><b>' + num.format(t.rto) + ' RTO</b><em>' + t.rate + '% of ' + num.format(t.orders) + '</em></span></li>';
        }).join('') : '<li class="dempty">No RTO in this period.</li>';
    }

    // ---- recent activity -----------------------------------------------------------------------
    function renderActivity() {
        var rows = data.activity.filter(function (a) { return state.act === 'all' || a.type === state.act; });
        $('actList').innerHTML = rows.length ? rows.map(function (a) {
            return '<li class="' + esc(a.tone) + '"><a href="' + esc(a.link) + '"><i class="dtype ' + esc(a.type) + '"></i><span class="dtxt"><b>' + esc(a.title) + '</b><em>' + esc(a.meta) + '</em></span><time>' + esc(a.ago) + '</time></a></li>';
        }).join('') : '<li class="dempty">Nothing here yet.</li>';
    }
    $('actFilter').addEventListener('click', function (e) {
        var b = e.target.closest('[data-t]'); if (!b) { return; }
        state.act = b.getAttribute('data-t');
        Array.prototype.forEach.call(this.querySelectorAll('button'), function (x) { x.classList.toggle('on', x === b); });
        renderActivity();
    });
    $('revMetric').addEventListener('click', function (e) {
        var b = e.target.closest('[data-m]'); if (!b) { return; }
        state.metric = b.getAttribute('data-m');
        Array.prototype.forEach.call(this.querySelectorAll('button'), function (x) { x.classList.toggle('on', x === b); });
        renderRevenue();
    });
    $('groupSeg').addEventListener('click', function (e) {
        var b = e.target.closest('[data-g]'); if (!b) { return; }
        state.group = b.getAttribute('data-g'); state.groupPicked = true; load();
    });
    $('cmpOn').addEventListener('change', function () { state.compare = this.checked; renderRevenue(); });

    function render() {
        C = colours();
        renderBar(); renderKpis(); renderRevenue(); renderVolume(); renderShipments(); renderInventory(); renderFinance(); renderTop(); renderStates(); renderActivity();
    }
    render();

    // Light and dark theme: redraw so axis text, grid lines and series colours follow the theme
    window.addEventListener('themechange', function () { setTimeout(render, 30); });

    // Keep the "x min ago" text and figures fresh while the tab is open
    setInterval(function () { if (!document.hidden) { load(); } }, 5 * 60 * 1000);
})();
