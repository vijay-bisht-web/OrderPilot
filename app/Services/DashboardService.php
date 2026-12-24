<?php

/**
 * Everything the dashboard shows, worked out from the real tables.
 *
 * One call, build(), returns a plain array that the page embeds on first load and that
 * /dashboard/data returns again when the date range, grouping or brand changes.
 *
 * Rules kept throughout:
 *  - Nothing is invented: a figure with no data behind it is left out, never estimated.
 *  - "Net revenue" = totals of orders that still count as sales, minus refunds given on them
 *    (the same definition the old dashboard used).
 *  - "Brand" = the store connection an order came from (orders.integration_id); manual orders have none.
 *  - Waiting-to-ship, COD awaiting and refunds due are "right now" figures: they do not depend on the date range.
 */
class DashboardService
{
    public const PRESETS = ['today' => 'Today', '7d' => 'Last 7 days', '30d' => 'Last 30 days', 'month' => 'This month',
                            'lastmonth' => 'Last month', 'all' => 'All time', 'custom' => 'Custom range'];
    public const GROUPS  = ['day' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly'];

    private const SALE   = "o.status NOT IN ('cancelled','returned')";
    private const BRAND_MANUAL = -1;

    /** Where orders come from and where parcels come back (RTO) from, by delivery state, for the chosen period. */
    private static function states(PDO $db, array $p, string $bSql, array $bArgs): array
    {
        $rows = self::run($db,
            "SELECT UPPER(TRIM(o.shipping_state)) AS st, COUNT(*) AS orders, SUM(o.rto_at IS NOT NULL) AS rto
             FROM orders o WHERE o.status <> 'cancelled' AND TRIM(o.shipping_state) <> ''
               AND o.created_at >= ? AND o.created_at < ? $bSql GROUP BY st",
            array_merge([$p['from']->format('Y-m-d 00:00:00'), (clone $p['to'])->modify('+1 day')->format('Y-m-d 00:00:00')], $bArgs))->fetchAll();

        $total = array_sum(array_column($rows, 'orders'));
        $shape = fn ($r) => ['state' => ucwords(strtolower($r['st'])), 'orders' => (int) $r['orders'], 'rto' => (int) $r['rto'],
                             'share' => $total ? round($r['orders'] / $total * 100, 1) : 0, 'rate' => $r['orders'] ? round($r['rto'] / $r['orders'] * 100, 1) : 0];

        $top = $rows;
        usort($top, fn ($a, $b) => [$b['orders'], $a['st']] <=> [$a['orders'], $b['st']]);

        $rto = array_filter($rows, fn ($r) => (int) $r['rto'] > 0);
        usort($rto, fn ($a, $b) => [$b['rto'], $b['orders']] <=> [$a['rto'], $a['orders']]);

        return ['total' => (int) $total, 'top' => array_map($shape, array_slice($top, 0, 6)), 'rto' => array_map($shape, array_slice($rto, 0, 6))];
    }

    /** Turns the request (range, from, to, group, brand) into safe, ready-to-use values. */
    public static function params(PDO $db, array $in): array
    {
        $today  = new DateTimeImmutable('today');
        $preset = (string) ($in['range'] ?? '30d');
        if (!isset(self::PRESETS[$preset])) {
            $preset = '30d';
        }

        switch ($preset) {
            case 'today':     [$from, $to] = [$today, $today]; break;
            case '7d':        [$from, $to] = [$today->modify('-6 days'), $today]; break;
            case 'month':     [$from, $to] = [$today->modify('first day of this month'), $today]; break;
            case 'lastmonth': [$from, $to] = [$today->modify('first day of last month'), $today->modify('last day of last month')]; break;
            case 'all':
                $first = $db->query('SELECT MIN(DATE(created_at)) FROM orders')->fetchColumn();
                [$from, $to] = [new DateTimeImmutable($first ?: $today->modify('-29 days')->format('Y-m-d')), $today];
                break;
            case 'custom':
                $f = dateParam((string) ($in['from'] ?? ''));
                $t = dateParam((string) ($in['to'] ?? ''));
                if ($f && $t) {
                    [$from, $to] = [new DateTimeImmutable($f), new DateTimeImmutable($t)];
                    if ($from > $to) {
                        [$from, $to] = [$to, $from];
                    }
                    break;
                }
                $preset = '30d';
                // no break: an unfinished custom range falls back to 30 days
            default:
                [$from, $to] = [$today->modify('-29 days'), $today];
        }

        // A range is capped at about 5 years so a typo cannot ask for thousands of buckets
        if ($from < $to->modify('-1830 days')) {
            $from = $to->modify('-1830 days');
        }

        $days  = (int) $from->diff($to)->days + 1;
        $group = (string) ($in['group'] ?? '');
        if (!isset(self::GROUPS[$group])) {
            $group = $days <= 62 ? 'day' : ($days <= 400 ? 'week' : 'month');
        }

        $brand = (int) ($in['brand'] ?? 0);
        if ($brand !== self::BRAND_MANUAL && $brand < 0) {
            $brand = 0;
        }

        // The comparison period: the same number of days straight before this one (none for "all time")
        $prev = $preset === 'all' ? null : [$from->modify("-$days days"), $from->modify('-1 day')];

        return compact('preset', 'from', 'to', 'days', 'group', 'brand', 'prev');
    }

    public static function build(PDO $db, array $in): array
    {
        $p = self::params($db, $in);
        [$bSql, $bArgs] = self::brandSql($p['brand']);

        $series  = self::series($db, $p['from'], $p['to'], $p['group'], $bSql, $bArgs);
        $current = self::totals($db, $p['from'], $p['to'], $bSql, $bArgs);
        $before  = $p['prev'] ? self::totals($db, $p['prev'][0], $p['prev'][1], $bSql, $bArgs) : null;

        // Previous-period revenue, lined up bucket by bucket with the current one
        $prevRevenue = $prevOrders = [];
        if ($p['prev']) {
            $old = self::series($db, $p['prev'][0], $p['prev'][1], $p['group'], $bSql, $bArgs);
            foreach (array_keys($series['labels']) as $i) {
                $prevRevenue[] = $old['revenue'][$i] ?? null;
                $prevOrders[]  = $old['orders'][$i] ?? null;
            }
        }

        $stock = InventoryService::summary($db);
        $now   = self::snapshot($db, $bSql, $bArgs);

        return [
            'generatedAt' => date('c'),
            'range'  => [
                'preset' => $p['preset'], 'label' => self::PRESETS[$p['preset']], 'group' => $p['group'],
                'from' => $p['from']->format('Y-m-d'), 'to' => $p['to']->format('Y-m-d'), 'days' => $p['days'],
                'prevFrom' => $p['prev'] ? $p['prev'][0]->format('Y-m-d') : null,
                'prevTo'   => $p['prev'] ? $p['prev'][1]->format('Y-m-d') : null,
                'brand' => $p['brand'],
            ],
            'brands' => self::brands($db),
            'sync'   => self::syncInfo($db),
            'kpi'    => [
                'orders'   => ['value' => $current['orders'], 'prev' => $before['orders'] ?? null, 'spark' => $series['orders']],
                'revenue'  => ['value' => $current['net'],    'prev' => $before['net'] ?? null,    'spark' => $series['revenue'],
                               'gross' => $current['gross'], 'refunds' => $current['refunds']],
                'pending'  => ['value' => $now['pending']],
                'codDue'   => ['value' => $now['codDue'], 'orders' => $now['codDueOrders']],
            ],
            'series' => $series + ['prevRevenue' => $prevRevenue, 'prevOrders' => $prevOrders],
            'shipments' => self::shipments($db, $p, $bSql, $bArgs, $now['pending']),
            'inventory' => self::inventory($db, $p, $bSql, $bArgs, $stock),
            'finance'   => self::finance($db, $p, $bSql, $bArgs, $now),
            'activity'  => self::activity($db, $bSql, $bArgs),
            'states'    => self::states($db, $p, $bSql, $bArgs),
            'alerts'    => self::alerts($db, $bSql, $bArgs, $stock),
        ];
    }

    // ---------------------------------------------------------------- helpers

    /** SQL and values that limit orders (alias o) to one brand. */
    private static function brandSql(int $brand): array
    {
        if ($brand === self::BRAND_MANUAL) {
            return [' AND o.integration_id IS NULL', []];
        }

        return $brand > 0 ? [' AND o.integration_id = ?', [$brand]] : ['', []];
    }

    private static function run(PDO $db, string $sql, array $args = []): PDOStatement
    {
        $statement = $db->prepare($sql);
        $statement->execute($args);

        return $statement;
    }

    /** First instant after the day, so "created_at < end" covers the whole last day. */
    private static function span(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return [$from->format('Y-m-d 00:00:00'), $to->modify('+1 day')->format('Y-m-d 00:00:00')];
    }

    private static function bucketSql(string $group, string $column = 'o.created_at'): string
    {
        return match ($group) {
            'week'  => "DATE($column - INTERVAL WEEKDAY($column) DAY)",
            'month' => "DATE_FORMAT($column, '%Y-%m-01')",
            default => "DATE($column)",
        };
    }

    /** Every bucket start between two dates, so empty days show as 0 instead of being skipped. */
    private static function buckets(DateTimeImmutable $from, DateTimeImmutable $to, string $group): array
    {
        $cursor = match ($group) {
            'week'  => $from->modify('monday this week'),
            'month' => $from->modify('first day of this month'),
            default => $from,
        };
        $step = ['day' => '+1 day', 'week' => '+1 week', 'month' => '+1 month'][$group];

        $keys = [];
        while ($cursor <= $to && count($keys) < 1900) {
            $keys[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify($step);
        }

        return $keys;
    }

    private static function label(string $key, string $group): string
    {
        $time = strtotime($key);

        return $group === 'month' ? date('M Y', $time) : date('d M', $time);
    }

    // ---------------------------------------------------------------- money and orders over time

    /** Orders, revenue (net of refunds) and COD/prepaid split for each day, week or month. */
    private static function series(PDO $db, DateTimeImmutable $from, DateTimeImmutable $to, string $group, string $bSql, array $bArgs): array
    {
        [$start, $end] = self::span($from, $to);
        $bucket = self::bucketSql($group);
        $keys   = self::buckets($from, $to, $group);

        $orders = $gross = $refunds = $cod = $prepaid = array_fill_keys($keys, 0);

        $rows = self::run($db,
            "SELECT $bucket AS b, COUNT(*) AS n, COALESCE(SUM(CASE WHEN " . self::SALE . " THEN o.total ELSE 0 END), 0) AS gross
             FROM orders o WHERE o.created_at >= ? AND o.created_at < ? $bSql GROUP BY b", array_merge([$start, $end], $bArgs))->fetchAll();
        foreach ($rows as $r) {
            if (isset($orders[$r['b']])) { $orders[$r['b']] = (int) $r['n']; $gross[$r['b']] = (float) $r['gross']; }
        }

        $rows = self::run($db,
            "SELECT $bucket AS b, COALESCE(SUM(f.amount), 0) AS refunded
             FROM refunds f JOIN orders o ON o.id = f.order_id
             WHERE " . self::SALE . " AND o.created_at >= ? AND o.created_at < ? $bSql GROUP BY b", array_merge([$start, $end], $bArgs))->fetchAll();
        foreach ($rows as $r) {
            if (isset($refunds[$r['b']])) { $refunds[$r['b']] = (float) $r['refunded']; }
        }

        $rows = self::run($db,
            "SELECT $bucket AS b, SUM(p.method = 'cod') AS cod, SUM(p.method = 'prepaid') AS prepaid
             FROM orders o JOIN payments p ON p.order_id = o.id
             WHERE o.created_at >= ? AND o.created_at < ? AND o.status <> 'cancelled' $bSql GROUP BY b", array_merge([$start, $end], $bArgs))->fetchAll();
        foreach ($rows as $r) {
            if (isset($cod[$r['b']])) { $cod[$r['b']] = (int) $r['cod']; $prepaid[$r['b']] = (int) $r['prepaid']; }
        }

        $revenue = [];
        foreach ($keys as $k) {
            $revenue[] = round($gross[$k] - $refunds[$k], 2);
        }

        return [
            'keys'    => $keys,
            'labels'  => array_map(fn ($k) => self::label($k, $group), $keys),
            'orders'  => array_values($orders),
            'revenue' => $revenue,
            'cod'     => array_values($cod),
            'prepaid' => array_values($prepaid),
        ];
    }

    /** Totals for one period (used for the KPI cards and the change against the period before). */
    private static function totals(PDO $db, DateTimeImmutable $from, DateTimeImmutable $to, string $bSql, array $bArgs): array
    {
        [$start, $end] = self::span($from, $to);
        $row = self::run($db,
            "SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN " . self::SALE . " THEN o.total ELSE 0 END), 0) AS gross
             FROM orders o WHERE o.created_at >= ? AND o.created_at < ? $bSql", array_merge([$start, $end], $bArgs))->fetch();
        $refunds = (float) self::run($db,
            "SELECT COALESCE(SUM(f.amount), 0) FROM refunds f JOIN orders o ON o.id = f.order_id
             WHERE " . self::SALE . " AND o.created_at >= ? AND o.created_at < ? $bSql", array_merge([$start, $end], $bArgs))->fetchColumn();

        return ['orders' => (int) $row['n'], 'gross' => (float) $row['gross'], 'refunds' => $refunds, 'net' => round((float) $row['gross'] - $refunds, 2)];
    }

    /** Figures that mean "right now": they ignore the date range on purpose. */
    private static function snapshot(PDO $db, string $bSql, array $bArgs): array
    {
        $pending = (int) self::run($db,
            "SELECT COUNT(*) FROM orders o WHERE o.status IN ('pending','confirmed','packed') $bSql", $bArgs)->fetchColumn();

        $cod = self::run($db,
            "SELECT COALESCE(SUM(p.amount), 0) AS amount, COUNT(*) AS n
             FROM payments p JOIN orders o ON o.id = p.order_id
             WHERE p.method = 'cod' AND p.status = 'paid' AND p.remitted_at IS NULL AND o.status = 'delivered' $bSql", $bArgs)->fetch();

        return ['pending' => $pending, 'codDue' => (float) $cod['amount'], 'codDueOrders' => (int) $cod['n']];
    }

    // ---------------------------------------------------------------- shipments

    private static function shipments(PDO $db, array $p, string $bSql, array $bArgs, int $pending): array
    {
        // Same date rule as the Shipments page (last scan, else created), so a click-through shows the same numbers
        $rows = self::run($db,
            'SELECT x.stage, COUNT(*) AS n FROM (SELECT ' . ShipmentService::stageCase('s') . " AS stage
                 FROM shipments s JOIN orders o ON o.id = s.order_id
                 WHERE DATE(COALESCE(s.last_scan_at, s.created_at)) BETWEEN ? AND ? $bSql) x GROUP BY x.stage",
            array_merge([$p['from']->format('Y-m-d'), $p['to']->format('Y-m-d')], $bArgs))->fetchAll(PDO::FETCH_KEY_PAIR);

        $from = $p['from']->format('Y-m-d');
        $to   = $p['to']->format('Y-m-d');
        $parts = [];
        foreach (ShipmentService::STAGES as $key => [$label]) {
            if ((int) ($rows[$key] ?? 0) > 0) {
                $parts[] = ['key' => $key, 'label' => $label, 'value' => (int) $rows[$key],
                            'link' => '/shipments?' . http_build_query(['filter' => $key, 'from' => $from, 'to' => $to])];
            }
        }
        // Orders not yet shipped (every date, since they are still waiting)
        $parts[] = ['key' => 'pending', 'label' => 'Pending dispatch', 'value' => $pending, 'link' => '/orders?status=dispatch'];

        return ['parts' => $parts, 'total' => array_sum(array_column($parts, 'value'))];
    }

    // ---------------------------------------------------------------- inventory

    private static function inventory(PDO $db, array $p, string $bSql, array $bArgs, array $stock): array
    {
        [$start, $end] = self::span($p['from'], $p['to']);
        $bucket = self::bucketSql($p['group'], 'm.created_at');
        $keys   = self::buckets($p['from'], $p['to'], $p['group']);
        $in = $out = array_fill_keys($keys, 0);

        $rows = self::run($db,
            "SELECT $bucket AS b, COALESCE(SUM(GREATEST(m.change_qty, 0)), 0) AS added, COALESCE(SUM(GREATEST(-m.change_qty, 0)), 0) AS removed
             FROM stock_movements m WHERE m.undone = 0 AND m.created_at >= ? AND m.created_at < ? GROUP BY b", [$start, $end])->fetchAll();
        foreach ($rows as $r) {
            if (isset($in[$r['b']])) { $in[$r['b']] = (int) $r['added']; $out[$r['b']] = (int) $r['removed']; }
        }

        $top = self::run($db,
            "SELECT i.product_name AS name, SUM(i.quantity) AS qty, SUM(i.quantity * i.unit_price) AS revenue
             FROM order_items i JOIN orders o ON o.id = i.order_id
             WHERE " . self::SALE . " AND o.created_at >= ? AND o.created_at < ? $bSql
             GROUP BY i.product_name ORDER BY qty DESC, revenue DESC LIMIT 6", array_merge([$start, $end], $bArgs))->fetchAll();

        $low = InventoryService::lowAt();
        $watch = $db->query(
            "SELECT v.id, v.sku, v.stock, v.size, v.colour, p.name FROM product_variants v JOIN products p ON p.id = v.product_id
             WHERE v.stock <= $low ORDER BY v.stock ASC, p.name ASC LIMIT 6")->fetchAll();

        return [
            'summary' => ['units' => (int) $stock['units'], 'low' => (int) $stock['low_n'], 'out' => (int) $stock['out_n'],
                          'variants' => (int) $stock['variants'], 'value' => (float) $stock['value'], 'lowAt' => $low],
            'movement' => ['labels' => array_map(fn ($k) => self::label($k, $p['group']), $keys), 'in' => array_values($in), 'out' => array_values($out)],
            'top' => array_map(fn ($r) => ['name' => $r['name'], 'qty' => (int) $r['qty'], 'revenue' => (float) $r['revenue']], $top),
            'watch' => array_map(fn ($r) => ['name' => $r['name'], 'sku' => $r['sku'], 'stock' => (int) $r['stock'],
                                              'detail' => trim(($r['size'] ?? '') . ' ' . ($r['colour'] ?? '')),
                                              'link' => '/inventory?' . http_build_query(['q' => $r['sku']])], $watch),
        ];
    }

    // ---------------------------------------------------------------- money in and out

    private static function finance(PDO $db, array $p, string $bSql, array $bArgs, array $now): array
    {
        $from = $p['from']->format('Y-m-d');
        $to   = $p['to']->format('Y-m-d');
        [$start, $end] = self::span($p['from'], $p['to']);

        // COD cash Delhivery actually paid over, by the date on the remittance report
        $bucket = self::bucketSql($p['group'], 'COALESCE(r.remitted_on, DATE(r.imported_at))');
        $keys   = self::buckets($p['from'], $p['to'], $p['group']);
        $paid   = array_fill_keys($keys, 0.0);
        $rows = self::run($db,
            "SELECT $bucket AS b, SUM(r.amount) AS amount FROM cod_remittances r LEFT JOIN orders o ON o.id = r.order_id
             WHERE r.match_status IN ('matched','accepted') AND COALESCE(r.remitted_on, DATE(r.imported_at)) BETWEEN ? AND ?" . $bSql . ' GROUP BY b',
            array_merge([$from, $to], $bArgs))->fetchAll();
        foreach ($rows as $r) {
            if (isset($paid[$r['b']])) { $paid[$r['b']] = round((float) $r['amount'], 2); }
        }

        $recon = self::run($db,
            "SELECT r.match_status AS s, COUNT(*) AS n, COALESCE(SUM(r.amount), 0) AS amount
             FROM cod_remittances r LEFT JOIN orders o ON o.id = r.order_id
             WHERE COALESCE(r.remitted_on, DATE(r.imported_at)) BETWEEN ? AND ?" . $bSql . ' GROUP BY r.match_status',
            array_merge([$from, $to], $bArgs))->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);

        $refundsDue = self::run($db,
            "SELECT COALESCE(SUM(due), 0) AS amount, COUNT(*) AS n FROM (
                SELECT p.amount - COALESCE((SELECT SUM(amount) FROM refunds WHERE order_id = o.id), 0) AS due
                FROM payments p JOIN orders o ON o.id = p.order_id
                WHERE o.status IN ('cancelled','returned') AND p.status = 'paid' $bSql) x WHERE due > 0.005", $bArgs)->fetch();

        $refunded = (float) self::run($db,
            "SELECT COALESCE(SUM(f.amount), 0) FROM refunds f JOIN orders o ON o.id = f.order_id
             WHERE f.refunded_at >= ? AND f.refunded_at < ? $bSql", array_merge([$start, $end], $bArgs))->fetchColumn();

        $ok = (int) ($recon['matched']['n'] ?? 0) + (int) ($recon['accepted']['n'] ?? 0);

        return [
            'codAwaiting' => $now['codDue'], 'codAwaitingOrders' => $now['codDueOrders'],
            'codRemitted' => round(array_sum($paid), 2),
            'refundsDue'  => round((float) $refundsDue['amount'], 2), 'refundsDueOrders' => (int) $refundsDue['n'],
            'refundedInRange' => round($refunded, 2),
            'reconciliation' => ['matched' => $ok, 'mismatch' => (int) ($recon['amount_mismatch']['n'] ?? 0), 'unknown' => (int) ($recon['unknown_awb']['n'] ?? 0)],
            'remitted' => ['labels' => array_map(fn ($k) => self::label($k, $p['group']), $keys), 'values' => array_values($paid)],
        ];
    }

    // ---------------------------------------------------------------- latest events

    private static function ago(?string $time): string
    {
        $seconds = max(0, time() - (int) strtotime((string) $time));

        return match (true) {
            $seconds < 60     => 'just now',
            $seconds < 3600   => (int) ($seconds / 60) . ' min ago',
            $seconds < 86400  => (int) ($seconds / 3600) . ' h ago',
            $seconds < 604800 => (int) ($seconds / 86400) . ' d ago',
            default           => date('d M', (int) strtotime((string) $time)),
        };
    }

    /** The latest orders, parcel updates, failed deliveries, stock drops and payments, newest first. */
    private static function activity(PDO $db, string $bSql, array $bArgs): array
    {
        $items = [];
        $add = function (string $type, string $title, string $meta, string $link, ?string $time, string $tone = '') use (&$items): void {
            if ($time) {
                $items[] = ['type' => $type, 'title' => $title, 'meta' => $meta, 'link' => $link, 'ts' => (int) strtotime($time), 'ago' => self::ago($time), 'tone' => $tone];
            }
        };
        $view = fn ($id) => '/orders/view?id=' . (int) $id;

        foreach (self::run($db, "SELECT o.id, o.order_number, o.shipping_name, o.total, o.created_at FROM orders o WHERE 1 = 1 $bSql ORDER BY o.id DESC LIMIT 6", $bArgs) as $r) {
            $add('order', 'New order ' . $r['order_number'], $r['shipping_name'] . ' · ' . money($r['total']), $view($r['id']), $r['created_at']);
        }

        $stage = ShipmentService::stageCase('s');
        foreach (self::run($db,
            "SELECT s.status, s.last_location, s.last_scan_at, o.id, o.order_number, $stage AS stage
             FROM shipments s JOIN orders o ON o.id = s.order_id WHERE s.last_scan_at IS NOT NULL $bSql ORDER BY s.last_scan_at DESC LIMIT 8", $bArgs) as $r) {
            $failed = $r['stage'] === 'failed';
            $add($failed ? 'failed' : 'shipment', ($failed ? 'Failed delivery · ' : '') . $r['status'], $r['order_number'] . ($r['last_location'] ? ' · ' . $r['last_location'] : ''),
                 $view($r['id']), $r['last_scan_at'], $failed ? 'warn' : '');
        }

        foreach (self::run($db,
            "SELECT n.reason, n.attempts, n.updated_at, o.id, o.order_number FROM ndr_cases n JOIN orders o ON o.id = n.order_id
             WHERE n.status = 'open' $bSql ORDER BY n.updated_at DESC LIMIT 5", $bArgs) as $r) {
            $add('failed', 'Needs attention · ' . ($r['reason'] ?: 'delivery failed'), $r['order_number'] . ' · attempt ' . (int) $r['attempts'], '/ndr', $r['updated_at'], 'warn');
        }

        $low = InventoryService::lowAt();
        foreach ($db->query(
            "SELECT m.stock_after, m.created_at, v.sku, p.name FROM stock_movements m
             JOIN product_variants v ON v.id = m.variant_id JOIN products p ON p.id = v.product_id
             WHERE m.undone = 0 AND m.change_qty < 0 AND m.stock_after <= $low ORDER BY m.id DESC LIMIT 5") as $r) {
            $add('stock', $r['stock_after'] <= 0 ? 'Out of stock · ' . $r['name'] : 'Low stock · ' . $r['name'], $r['sku'] . ' · ' . max(0, (int) $r['stock_after']) . ' left',
                 '/inventory?' . http_build_query(['q' => $r['sku']]), $r['created_at'], $r['stock_after'] <= 0 ? 'bad' : 'warn');
        }

        foreach (self::run($db,
            "SELECT p.amount, p.method, p.paid_at, p.remitted_at, o.id, o.order_number FROM payments p JOIN orders o ON o.id = p.order_id
             WHERE p.paid_at IS NOT NULL $bSql ORDER BY p.paid_at DESC LIMIT 5", $bArgs) as $r) {
            $add('payment', ($r['method'] === 'cod' ? 'COD collected ' : 'Payment received ') . money($r['amount']), $r['order_number'] . ($r['remitted_at'] ? ' · remitted' : ''),
                 $view($r['id']), $r['paid_at'], 'good');
        }

        usort($items, fn ($a, $b) => $b['ts'] <=> $a['ts']);

        return array_slice($items, 0, 16);
    }

    // ---------------------------------------------------------------- bell, brands, sync

    /** What needs the owner's attention right now, each with a link to fix it. */
    private static function alerts(PDO $db, string $bSql, array $bArgs, array $stock): array
    {
        $ndr  = (int) self::run($db, "SELECT COUNT(*) FROM ndr_cases n JOIN orders o ON o.id = n.order_id WHERE n.status = 'open' $bSql", $bArgs)->fetchColumn();
        $late = (int) self::run($db, "SELECT COUNT(*) FROM orders o WHERE o.status IN ('pending','confirmed','packed') AND o.created_at < (NOW() - INTERVAL 2 DAY) $bSql", $bArgs)->fetchColumn();
        $mismatch = (int) $db->query("SELECT COUNT(*) FROM cod_remittances WHERE match_status IN ('amount_mismatch','unknown_awb')")->fetchColumn();

        $all = [
            ['Failed deliveries need action', $ndr, '/ndr', 'bad'],
            ['Orders waiting to ship for over 2 days', $late, '/orders?status=dispatch', 'warn'],
            ['Variants out of stock', (int) $stock['out_n'], '/inventory?status=out', 'bad'],
            ['Variants running low', (int) $stock['low_n'], '/inventory?status=low', 'warn'],
            ['COD remittances that do not match', $mismatch, '/payments', 'warn'],
        ];

        return array_values(array_map(fn ($a) => ['text' => $a[0], 'count' => $a[1], 'link' => $a[2], 'tone' => $a[3]], array_filter($all, fn ($a) => $a[1] > 0)));
    }

    private static function brands(PDO $db): array
    {
        $list = [['id' => 0, 'label' => 'All brands']];
        foreach ($db->query("SELECT id, label FROM integrations WHERE provider IN ('shopify','woocommerce') ORDER BY label")->fetchAll() as $r) {
            $list[] = ['id' => (int) $r['id'], 'label' => $r['label']];
        }
        if ((int) $db->query("SELECT COUNT(*) FROM orders WHERE integration_id IS NULL")->fetchColumn() > 0 && count($list) > 1) {
            $list[] = ['id' => self::BRAND_MANUAL, 'label' => 'Manual orders'];
        }

        return $list;
    }

    private static function syncInfo(PDO $db): array
    {
        $last = $db->query('SELECT MAX(last_synced_at) FROM integrations WHERE is_active = 1')->fetchColumn();
        $auto = AutoSync::lastRun();
        $time = max($last ? (int) strtotime($last) : 0, $auto ?: 0);

        return ['at' => $time ? date('d M Y, h:i A', $time) : null, 'ago' => $time ? self::ago(date('Y-m-d H:i:s', $time)) : null];
    }
}
