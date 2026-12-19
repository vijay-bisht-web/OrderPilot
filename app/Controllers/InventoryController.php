<?php

/**
 * Stock levels per variant: filters (in / low / out), quick +/- editing with one Save,
 * bulk add / remove / set for a selection or for everything matching a filter,
 * CSV export, per-variant history and Undo. Every change goes through the stock ledger.
 */
class InventoryController
{
    private const PER_PAGE = [20, 40, 60, 80, 100];
    private const MAX_STOCK = 9999999;

    // ---- Listing -------------------------------------------------------------------------------

    public function index(): void
    {
        $db = getConnection();
        [$status, $q, $sort, $per] = $this->readFilters($_GET);
        [$where, $args] = $this->where($status, $q);

        // matching variants (for "select all matching") and matching products (the page is made of whole products)
        $count = $db->prepare("SELECT COUNT(*), COUNT(DISTINCT p.id) FROM product_variants v JOIN products p ON p.id = v.product_id WHERE $where");
        $count->execute($args);
        [$total, $productTotal] = array_map('intval', $count->fetch(PDO::FETCH_NUM));

        [$page, $offset, $pages] = paginate($productTotal, $per);

        $ids = $db->prepare(
            "SELECT p.id FROM products p JOIN product_variants v ON v.product_id = p.id
             WHERE $where GROUP BY p.id ORDER BY " . $this->groupOrder($sort) . " LIMIT $per OFFSET $offset"
        );
        $ids->execute($args);
        $ids = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));

        $rows = [];
        if ($ids) {
            $in   = implode(',', $ids);
            $rows = $db->prepare(
                "SELECT v.id, v.sku, v.size, v.colour, v.price, v.stock, p.id AS product_id, p.name AS product_name, p.is_active
                 FROM product_variants v JOIN products p ON p.id = v.product_id
                 WHERE $where AND p.id IN ($in) ORDER BY FIELD(p.id, $in), v.colour, v.id"
            );
            $rows->execute($args);
            $rows = $rows->fetchAll();
        }

        // product -> colour -> variants, in page order
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['product_id']]['name']      = $row['product_name'];
            $groups[$row['product_id']]['is_active'] = $row['is_active'];
            $groups[$row['product_id']]['colours'][(string) $row['colour']][] = $row;
        }

        $summary = InventoryService::summary($db);

        $undo = $_SESSION['inv_undo'] ?? null;
        if ($undo && (time() - (int) $undo['at']) > 1800) {   // an undo offer lasts 30 minutes
            unset($_SESSION['inv_undo']);
            $undo = null;
        }

        view('inventory', [
            'rows' => $rows, 'groups' => $groups, 'productTotal' => $productTotal, 'summary' => $summary, 'total' => $total, 'page' => $page, 'pages' => $pages,
            'per' => $per, 'status' => $status, 'q' => $q, 'sort' => $sort, 'undo' => $undo,
            'lowAt' => InventoryService::lowAt(), 'perOptions' => self::PER_PAGE,
        ]);
    }

    // ---- Changes ---------------------------------------------------------------------------------

    /** Copies products, SKUs, prices, stock and SEO text from the connected Shopify store. Read only on the store side. */
    public function shopifyImport(): void
    {
        $shop = Integrations::active('shopify');

        if (!$shop) {
            flash('danger', 'Shopify is not connected. Add it under Settings first.');
            redirect('/inventory');
        }

        @set_time_limit(180);

        try {
            $client = new ShopifyClient($shop['id'], $shop['config']);
            $result = ProductImporter::fromStore(getConnection(), $client->fetchProducts(), !empty($_POST['update_stock']));
            logActivity('shopify_products_import', 'integration', $shop['id'], $result['message']);
            flash('success', 'Shopify products: ' . $result['message']);
        } catch (Throwable $exception) {
            $hint = str_contains($exception->getMessage(), 'ACCESS_DENIED') || stripos($exception->getMessage(), 'scope') !== false
                ? ' Add the read_products and read_inventory scopes to the Shopify app, release a new version and update the app on the store.' : '';
            flash('danger', 'Could not copy from Shopify: ' . $exception->getMessage() . $hint);
        }

        redirect('/inventory');
    }

    /** "Retry now" on the banner: sends everything still waiting for Shopify. */
    public function shopifyPush(): void
    {
        if (!StockPush::enabled()) {
            flash('danger', 'Sending stock to Shopify is off or Shopify is not connected (Settings).');
            redirect('/inventory');
        }

        @set_time_limit(120);
        $result = StockPush::flush(getConnection(), true);
        flash($result['failed'] ? 'danger' : 'success', 'Shopify stock: ' . $result['message']);
        redirect('/inventory');
    }

    /** Saves the +/- edits from the grid. Each change carries the number the admin saw ("from"), so a row that changed meanwhile is skipped, not overwritten. */
    public function save(): void
    {
        $changes = json_decode((string) ($_POST['changes'] ?? ''), true);
        $back    = backTo('/inventory');

        if (!is_array($changes) || !$changes || count($changes) > 500) {
            flash('danger', 'Nothing to save.');
            redirect($back);
        }

        $db    = getConnection();
        $batch = InventoryService::newBatch();
        $done  = 0;
        $conflicts = [];

        $db->beginTransaction();

        try {
            $read = $db->prepare('SELECT sku, stock FROM product_variants WHERE id = ? FOR UPDATE');

            foreach ($changes as $id => $change) {
                $id   = (int) $id;
                $from = filter_var($change['from'] ?? null, FILTER_VALIDATE_INT);
                $to   = filter_var($change['to'] ?? null, FILTER_VALIDATE_INT);

                if ($id < 1 || $from === false || $to === false || $to < 0 || $to > self::MAX_STOCK) {
                    throw new InvalidArgumentException('One of the stock numbers is not valid (use whole numbers from 0 to ' . number_format(self::MAX_STOCK) . ').');
                }

                $read->execute([$id]);
                $row = $read->fetch();

                if (!$row) {
                    continue;
                }
                if ((int) $row['stock'] !== $from) {
                    $conflicts[] = $row['sku'] . ' is now ' . $row['stock'];
                    continue;
                }
                if ($to === $from) {
                    continue;
                }

                InventoryService::set($db, $id, $to, 'manual', ['batch' => $batch]);
                $done++;
            }

            $db->commit();
        } catch (InvalidArgumentException $exception) {
            $db->rollBack();
            flash('danger', $exception->getMessage());
            redirect($back);
        }

        if ($done) {
            logActivity('inventory_edit', 'inventory', null, "$done variant(s)");
            $this->offerUndo($batch, $done, "Stock edited for $done variant" . ($done === 1 ? '' : 's'));
            flash('success', "Saved: stock updated for $done variant" . ($done === 1 ? '' : 's') . '.');
        }
        if ($conflicts) {
            flash('warning', count($conflicts) . ' row(s) were changed by someone or something else while you were editing, so they were not overwritten: '
                . implode('; ', array_slice($conflicts, 0, 5)) . (count($conflicts) > 5 ? '...' : '') . '. Check the new numbers and edit again.');
        }
        if (!$done && !$conflicts) {
            flash('info', 'No changes to save.');
        }

        redirect($back);
    }

    /** Adds, removes or sets the same quantity on selected rows, or on every row matching the current filter. */
    public function bulk(): void
    {
        $back = backTo('/inventory');
        $mode = $_POST['mode'] ?? '';
        $qty  = filter_var($_POST['qty'] ?? '', FILTER_VALIDATE_INT);
        $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 200);

        if (!in_array($mode, ['add', 'remove', 'set'], true) || $qty === false || $qty < 0 || $qty > self::MAX_STOCK || ($mode !== 'set' && $qty < 1)) {
            flash('danger', 'Choose Add, Remove or Set and enter a whole number' . ($mode === 'set' ? '.' : ' above zero.'));
            redirect($back);
        }

        if (($_POST['scope'] ?? '') === 'filter') {
            [$status, $q] = $this->readFilters($_POST);
            [$where, $args] = $this->where($status, $q);
        } else {
            $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) ($_POST['ids'] ?? ''))), fn ($n) => $n > 0)));

            if (!$ids || count($ids) > 2000) {
                flash('danger', 'Select at least one row (or use "select all matching" for more than 2,000).');
                redirect($back);
            }

            $where = 'v.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $args  = $ids;
        }

        // new stock for each row; the same expression is used to log and to update
        $new = match ($mode) {
            'add'    => 'GREATEST(v.stock + ?, 0)',
            'remove' => 'GREATEST(v.stock - ?, 0)',
            'set'    => '?',
        };

        $db    = getConnection();
        $batch = InventoryService::newBatch();
        $from  = 'FROM product_variants v JOIN products p ON p.id = v.product_id';

        $db->beginTransaction();

        $clamped = 0;
        if ($mode === 'remove') {
            $c = $db->prepare("SELECT COALESCE(SUM(v.stock < ?), 0) $from WHERE $where");
            $c->execute(array_merge([$qty], $args));
            $clamped = (int) $c->fetchColumn();
        }

        $log = $db->prepare(
            "INSERT INTO stock_movements (variant_id, change_qty, stock_after, reason, note, batch, admin_id)
             SELECT v.id, ($new) - v.stock, $new, 'bulk', ?, ?, ? $from WHERE $where AND ($new) <> v.stock"
        );
        $log->execute(array_merge([$qty, $qty, $note ?: null, $batch, $_SESSION['admin_id'] ?? null], $args, [$qty]));
        $changed = $log->rowCount();

        $db->prepare("UPDATE product_variants v JOIN products p ON p.id = v.product_id SET v.stock = $new WHERE $where")
           ->execute(array_merge([$qty], $args));

        StockPush::enqueueBatch($db, $batch);
        $db->commit();

        if ($changed === 0) {
            flash('info', 'Nothing changed: those rows already have that stock.');
            redirect($back);
        }

        $verb = ['add' => "Added $qty to", 'remove' => "Removed $qty from", 'set' => "Set stock to $qty for"][$mode];
        logActivity('inventory_bulk', 'inventory', null, "$mode $qty on $changed variant(s)");
        $this->offerUndo($batch, $changed, "$verb $changed variant" . ($changed === 1 ? '' : 's'));
        flash('success', "$verb $changed variant" . ($changed === 1 ? '' : 's') . '.'
            . ($clamped ? " $clamped of them had less than $qty, so they went to 0 (stock never goes below zero)." : ''));

        redirect($back);
    }

    /** Reverses the last change from this session (only while those rows were not changed since: it subtracts the same amounts). */
    public function undo(): void
    {
        $offer = $_SESSION['inv_undo'] ?? null;
        $batch = (string) ($_POST['batch'] ?? '');

        if (!$offer || !hash_equals((string) $offer['batch'], $batch)) {
            flash('danger', 'There is nothing to undo.');
            redirect('/inventory');
        }

        $db      = getConnection();
        $newBatch = InventoryService::newBatch();
        $reasons = "m.reason IN ('manual','bulk','import') AND m.undone = 0";

        $db->beginTransaction();

        $log = $db->prepare(
            "INSERT INTO stock_movements (variant_id, change_qty, stock_after, reason, note, batch, admin_id)
             SELECT v.id, GREATEST(v.stock - m.change_qty, 0) - v.stock, GREATEST(v.stock - m.change_qty, 0), 'undo', 'Undo of an earlier change', ?, ?
             FROM stock_movements m JOIN product_variants v ON v.id = m.variant_id WHERE m.batch = ? AND $reasons"
        );
        $log->execute([$newBatch, $_SESSION['admin_id'] ?? null, $batch]);
        $reverted = $log->rowCount();

        $db->prepare(
            "UPDATE product_variants v JOIN stock_movements m ON m.variant_id = v.id
             SET v.stock = GREATEST(v.stock - m.change_qty, 0) WHERE m.batch = ? AND $reasons"
        )->execute([$batch]);

        $db->prepare("UPDATE stock_movements m SET m.undone = 1 WHERE m.batch = ? AND $reasons")->execute([$batch]);
        StockPush::enqueueBatch($db, $newBatch);
        $db->commit();

        unset($_SESSION['inv_undo']);
        logActivity('inventory_undo', 'inventory', null, "$reverted variant(s)");
        flash('success', "Undone: $reverted variant" . ($reverted === 1 ? '' : 's') . ' went back.');

        redirect(backTo('/inventory'));
    }

    // ---- Read-only extras ----------------------------------------------------------------------------

    /** JSON for the History popup: the last 40 stock changes of one variant. */
    public function history(): void
    {
        $id = (int) ($_GET['id'] ?? 0);
        $db = getConnection();

        $variant = $db->prepare('SELECT v.sku, v.size, v.colour, v.stock, p.name FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?');
        $variant->execute([$id]);
        $variant = $variant->fetch();

        header('Content-Type: application/json');

        if (!$variant) {
            http_response_code(404);
            echo json_encode(['error' => 'Not found']);
            return;
        }

        $moves = $db->prepare(
            'SELECT m.created_at, m.change_qty, m.stock_after, m.reason, m.note, m.undone, o.order_number
             FROM stock_movements m LEFT JOIN orders o ON o.id = m.order_id
             WHERE m.variant_id = ? ORDER BY m.id DESC LIMIT 40'
        );
        $moves->execute([$id]);

        echo json_encode([
            'variant' => $variant,
            'moves'   => array_map(fn ($m) => [
                'at' => date('d M Y, h:i A', strtotime($m['created_at'])), 'change' => (int) $m['change_qty'], 'after' => (int) $m['stock_after'],
                'reason' => InventoryService::REASONS[$m['reason']] ?? $m['reason'], 'note' => $m['note'], 'order' => $m['order_number'], 'undone' => (bool) $m['undone'],
            ], $moves->fetchAll()),
        ]);
    }

    // ---- Stock history page ---------------------------------------------------------------------------

    private const LOG_KINDS = [
        'mine'   => ['Changed in OrderPilot (edits, bulk, CSV, undo)', ['manual', 'bulk', 'import', 'undo']],
        'orders' => ['Orders (placed, cancelled, returned)', ['order', 'restock']],
        'shopify' => ['Coming from Shopify (sync, product copy)', ['sync', 'shopify']],
        'all'    => ['Everything', []],
    ];

    /** @return array{0: string, 1: array, 2: array} filters, WHERE text and its values */
    private function logFilters(array $src): array
    {
        $date = static fn ($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) && strtotime((string) $v) ? (string) $v : '';
        $kind = isset(self::LOG_KINDS[$src['kind'] ?? '']) ? $src['kind'] : 'mine';
        $dir  = in_array($src['dir'] ?? '', ['added', 'removed'], true) ? $src['dir'] : '';
        $fresh = !isset($src['kind']) && !isset($src['from']);   // first visit: last 30 days; after that exactly what the form says
        $from = $fresh ? date('Y-m-d', strtotime('-29 days')) : $date($src['from'] ?? '');
        $to   = $date($src['to'] ?? '');
        $q    = mb_substr(trim((string) ($src['q'] ?? '')), 0, 100);
        $f    = compact('kind', 'dir', 'from', 'to', 'q');

        $parts = ['1 = 1'];
        $args  = [];

        $reasons = self::LOG_KINDS[$kind][1];
        if ($reasons) {
            $parts[] = 'm.reason IN (' . implode(',', array_fill(0, count($reasons), '?')) . ')';
            array_push($args, ...$reasons);
        }
        if ($dir === 'added') {
            $parts[] = 'm.change_qty > 0';
        } elseif ($dir === 'removed') {
            $parts[] = 'm.change_qty < 0';
        }
        if ($from !== '') {
            $parts[] = 'm.created_at >= ?';
            $args[]  = $from . ' 00:00:00';
        }
        if ($to !== '') {
            $parts[] = 'm.created_at < ?';
            $args[]  = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
        }
        if ($q !== '') {
            $like    = '%' . addcslashes($q, '%_\\') . '%';
            $parts[] = '(p.name LIKE ? OR v.sku LIKE ? OR v.colour LIKE ? OR v.size LIKE ? OR m.note LIKE ?)';
            array_push($args, $like, $like, $like, $like, $like);
        }

        return [$f, implode(' AND ', $parts), $args];
    }

    private const LOG_FROM = 'FROM stock_movements m
        JOIN product_variants v ON v.id = m.variant_id JOIN products p ON p.id = v.product_id
        LEFT JOIN admins a ON a.id = m.admin_id LEFT JOIN orders o ON o.id = m.order_id';

    /** Every stock change: when, which product and variant, how many, by whom. Default: what was changed in OrderPilot in the last 30 days. */
    public function log(): void
    {
        [$f, $where, $args] = $this->logFilters($_GET);
        $db = getConnection();

        $sum = $db->prepare("SELECT COUNT(*) n, COALESCE(SUM(GREATEST(m.change_qty, 0)), 0) added, COALESCE(SUM(LEAST(m.change_qty, 0)), 0) removed, COUNT(DISTINCT m.variant_id) variants " . self::LOG_FROM . " WHERE $where");
        $sum->execute($args);
        $sum = $sum->fetch();

        [$page, $offset, $pages] = paginate((int) $sum['n'], 50);

        $rows = $db->prepare(
            "SELECT m.created_at, m.change_qty, m.stock_after, m.reason, m.note, m.undone, p.id AS product_id, p.name AS product, v.sku, v.size, v.colour,
                    a.name AS admin, o.order_number " . self::LOG_FROM . " WHERE $where ORDER BY m.id DESC LIMIT 50 OFFSET $offset"
        );
        $rows->execute($args);

        view('inventory_log', ['f' => $f, 'sum' => $sum, 'rows' => $rows->fetchAll(), 'page' => $page, 'pages' => $pages, 'kinds' => self::LOG_KINDS]);
    }

    public function logExport(): void
    {
        [, $where, $args] = $this->logFilters($_GET);
        logActivity('export', 'inventory_history');

        $stmt = getConnection()->prepare(
            "SELECT m.created_at, p.name, v.sku, v.colour, v.size, m.change_qty, m.stock_after, m.reason, m.note, a.name, o.order_number, m.undone "
            . self::LOG_FROM . " WHERE $where ORDER BY m.id DESC LIMIT 100000"
        );
        $stmt->execute($args);

        $rows = (function () use ($stmt) {
            while ($r = $stmt->fetch(PDO::FETCH_NUM)) {
                yield [$r[0], $r[1], $r[2], $r[3], $r[4], $r[5], $r[6], InventoryService::REASONS[$r[7]] ?? $r[7], $r[8], $r[9], $r[10], $r[11] ? 'Yes' : ''];
            }
        })();

        csvDownload('stock-history-' . date('Y-m-d') . '.csv', ['Date and time', 'Product', 'SKU', 'Colour', 'Size', 'Change', 'Stock after', 'Source', 'Note', 'Changed by', 'Order', 'Undone'], $rows);
    }

    /** Downloads the rows matching the current filter. */
    public function export(): void
    {
        [$status, $q, $sort] = $this->readFilters($_GET);
        [$where, $args] = $this->where($status, $q);
        logActivity('export', 'inventory');

        $stmt = getConnection()->prepare(
            "SELECT p.name, v.sku, v.colour, v.size, v.price, v.stock, p.is_active
             FROM product_variants v JOIN products p ON p.id = v.product_id WHERE $where ORDER BY " . $this->orderBy($sort)
        );
        $stmt->execute($args);

        $rows = (function () use ($stmt) {
            while ($r = $stmt->fetch(PDO::FETCH_NUM)) {
                $stock = (int) $r[5];
                yield [$r[0], $r[1], $r[2], $r[3], $r[4], $stock, ['out' => 'Out of stock', 'low' => 'Low stock', 'in' => 'In stock'][InventoryService::status($stock)],
                       number_format(max($stock, 0) * (float) $r[4], 2, '.', ''), $r[6] ? 'Yes' : 'No'];
            }
        })();

        csvDownload('inventory-' . date('Y-m-d') . '.csv', ['Product', 'SKU', 'Colour', 'Size', 'Price', 'Stock', 'Status', 'Stock value', 'Active'], $rows);
    }

    // ---- Helpers ---------------------------------------------------------------------------------------

    private function readFilters(array $src): array
    {
        $status = in_array($src['status'] ?? '', ['in', 'low', 'out'], true) ? $src['status'] : '';
        $q      = mb_substr(trim((string) ($src['q'] ?? '')), 0, 100);
        $sort   = in_array($src['sort'] ?? '', ['name', 'stock_asc', 'stock_desc', 'value', 'recent'], true) ? $src['sort'] : 'name';
        $perRaw = (int) ($src['per'] ?? 20);
        $per    = in_array($perRaw, self::PER_PAGE, true) ? $perRaw : 20;

        return [$status, $q, $sort, $per];
    }

    /** @return array{0: string, 1: array} WHERE text (no user data inside) and its values */
    private function where(string $status, string $q): array
    {
        $low   = InventoryService::lowAt();
        $parts = ['1 = 1'];
        $args  = [];

        if ($status === 'out') {
            $parts[] = 'v.stock <= 0';
        } elseif ($status === 'low') {
            $parts[] = "v.stock > 0 AND v.stock <= $low";
        } elseif ($status === 'in') {
            $parts[] = "v.stock > $low";
        }

        if ($q !== '') {
            $like    = '%' . addcslashes($q, '%_\\') . '%';
            $parts[] = '(p.name LIKE ? OR v.sku LIKE ? OR v.colour LIKE ? OR v.size LIKE ?)';
            array_push($args, $like, $like, $like, $like);
        }

        return [implode(' AND ', $parts), $args];
    }

    /** Order of whole products on the page (one row per product, so the sort uses the product's variants together). */
    private function groupOrder(string $sort): string
    {
        return match ($sort) {
            'stock_asc'  => 'MIN(v.stock) ASC, p.name, p.id',
            'stock_desc' => 'SUM(GREATEST(v.stock, 0)) DESC, p.name, p.id',
            'value'      => 'SUM(GREATEST(v.stock, 0) * v.price) DESC, p.name, p.id',
            'recent'     => 'MAX(v.id) DESC, p.id',
            default      => 'p.name, p.id',
        };
    }

    private function orderBy(string $sort): string
    {
        return match ($sort) {
            'stock_asc'  => 'v.stock ASC, p.name, v.sku',
            'stock_desc' => 'v.stock DESC, p.name, v.sku',
            'value'      => '(GREATEST(v.stock, 0) * v.price) DESC, p.name',
            'recent'     => 'v.id DESC',
            default      => 'p.name, v.sku',
        };
    }

    private function offerUndo(string $batch, int $count, string $label): void
    {
        $_SESSION['inv_undo'] = ['batch' => $batch, 'count' => $count, 'label' => $label, 'at' => time()];
    }
}
