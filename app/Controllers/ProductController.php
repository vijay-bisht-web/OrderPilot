<?php

class ProductController
{
    private const PER_PAGE = [20, 40, 60];

    public function index(string $error = ''): void
    {
        $db     = getConnection();
        $q      = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
        $filter = in_array($_GET['filter'] ?? '', ['ready', 'needs', 'hidden'], true) ? $_GET['filter'] : '';
        $perRaw = (int) ($_GET['per'] ?? 20);
        $per    = in_array($perRaw, self::PER_PAGE, true) ? $perRaw : 20;

        // "SEO ready" = a meta title and a meta description, both of good length (same numbers as app/Core/Seo.php)
        $ready = 'CHAR_LENGTH(COALESCE(p.meta_title, \'\')) BETWEEN ' . Seo::TITLE_MIN . ' AND ' . Seo::TITLE_WARN
               . ' AND CHAR_LENGTH(COALESCE(p.meta_description, \'\')) BETWEEN ' . Seo::DESC_MIN . ' AND ' . Seo::DESC_WARN;

        $parts = ['1 = 1'];
        $args  = [];

        if ($q !== '') {
            $like    = '%' . addcslashes($q, '%_\\') . '%';
            $parts[] = '(p.name LIKE ? OR p.handle LIKE ? OR EXISTS (SELECT 1 FROM product_variants x WHERE x.product_id = p.id AND x.sku LIKE ?))';
            array_push($args, $like, $like, $like);
        }
        if ($filter === 'ready') {
            $parts[] = "($ready)";
        } elseif ($filter === 'needs') {
            $parts[] = "NOT ($ready)";
        } elseif ($filter === 'hidden') {
            $parts[] = 'p.is_active = 0';
        }
        $where = implode(' AND ', $parts);

        $count = $db->prepare("SELECT COUNT(*) FROM products p WHERE $where");
        $count->execute($args);
        $total = (int) $count->fetchColumn();
        [$page, $offset, $pages] = paginate($total, $per);

        $low = InventoryService::lowAt();
        $stmt = $db->prepare(
            "SELECT p.id, p.name, p.description, p.handle, p.meta_title, p.meta_description, p.is_active,
                    COUNT(v.id) AS variants, COALESCE(SUM(GREATEST(v.stock, 0)), 0) AS stock,
                    COALESCE(SUM(v.stock <= 0), 0) AS out_n, COALESCE(SUM(v.stock > 0 AND v.stock <= $low), 0) AS low_n
             FROM products p LEFT JOIN product_variants v ON v.product_id = p.id
             WHERE $where GROUP BY p.id ORDER BY p.id DESC LIMIT $per OFFSET $offset"
        );
        $stmt->execute($args);
        $products = $stmt->fetchAll();

        $counts = $db->query(
            "SELECT COUNT(*) AS total, COALESCE(SUM($ready), 0) AS ready_n, COALESCE(SUM(p.is_active = 0), 0) AS hidden_n,
                    COALESCE(SUM(COALESCE(p.meta_title, '') = ''), 0) AS no_title, COALESCE(SUM(COALESCE(p.meta_description, '') = ''), 0) AS no_desc,
                    COALESCE(SUM(CHAR_LENGTH(COALESCE(p.meta_title, '')) > " . Seo::TITLE_WARN . "), 0) AS long_title,
                    COALESCE(SUM(CHAR_LENGTH(COALESCE(p.meta_description, '')) > " . Seo::DESC_WARN . "), 0) AS long_desc
             FROM products p"
        )->fetch();

        $company = require ROOT_PATH . '/config/company.php';

        view('products', [
            'products' => $products, 'error' => $error, 'q' => $q, 'filter' => $filter, 'per' => $per, 'perOptions' => self::PER_PAGE,
            'total' => $total, 'page' => $page, 'pages' => $pages, 'counts' => $counts, 'store' => (string) ($company['name'] ?? ''),
            'domain' => (string) ($company['website'] ?? 'yourstore.com'),
        ]);
    }

    public function store(): void
    {
        checkCsrf();

        $name        = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');

        if ($name === '') {
            $this->index('Product name is required.');
            return;
        }

        $statement = getConnection()->prepare('INSERT INTO products (name, description) VALUES (?, ?)');
        $statement->execute([$name, $description]);
        logActivity('product_created', 'product', (int) getConnection()->lastInsertId(), mb_substr($name, 0, 100));

        header('Location: /products');
        exit;
    }
        public function variants(int $productId, string $error = ''): void
    {
        $db = getConnection();

        $statement = $db->prepare('SELECT * FROM products WHERE id = ?');
        $statement->execute([$productId]);
        $product = $statement->fetch();

        if (!$product) {
            http_response_code(404);
            exit('Product not found');
        }

        $statement = $db->prepare('SELECT * FROM product_variants WHERE product_id = ? ORDER BY id');
        $statement->execute([$productId]);
        $variants = $statement->fetchAll();

        ob_start();
        require __DIR__ . '/../Views/variants.php';
        $content = ob_get_clean();

        require __DIR__ . '/../Views/layouts/main.php';
    }

    public function storeVariant(): void
    {
        checkCsrf();

        $productId = (int) ($_POST['product_id'] ?? 0);
        $sku       = trim($_POST['sku'] ?? '');
        $size      = trim($_POST['size'] ?? '');
        $colour    = trim($_POST['colour'] ?? '');
        $price     = filter_var($_POST['price'] ?? '', FILTER_VALIDATE_FLOAT);
        $stock     = filter_var($_POST['stock'] ?? '', FILTER_VALIDATE_INT);
        $gst       = filter_var($_POST['gst_percent'] ?? '0', FILTER_VALIDATE_FLOAT);

        if ($sku === '' || $price === false || $price < 0 || $stock === false || $stock < 0) {
            $this->variants($productId, 'Enter a SKU, a valid price and stock.');
            return;
        }

        if ($gst === false || $gst < 0 || $gst > 100) {
            $this->variants($productId, 'GST % must be between 0 and 100.');
            return;
        }

        try {
            getConnection()->prepare(
                'INSERT INTO product_variants (product_id, sku, size, colour, price, gst_percent, stock)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$productId, $sku, $size, $colour, $price, $gst, $stock]);
            InventoryService::log(getConnection(), (int) getConnection()->lastInsertId(), $stock, 'initial');
            logActivity('variant_created', 'product', $productId, $sku);
        } catch (PDOException $exception) {
            if ($exception->getCode() !== '23000') {
                throw $exception;
            }
            $this->variants($productId, 'Could not save. This SKU may already exist.');
            return;
        }

        header('Location: /products/variants?id=' . $productId);
        exit;
    }

    /** Downloads every product variant as CSV. */
    public function export(): void
    {
        logActivity('export', 'products');
        $rows = getConnection()->query(
            'SELECT p.name, p.description, v.sku, v.size, v.colour, v.price, v.gst_percent, v.stock, p.is_active
             FROM product_variants v
             JOIN products p ON p.id = v.product_id
             ORDER BY p.name, v.sku'
        )->fetchAll(PDO::FETCH_NUM);

        csvDownload('products-' . date('Y-m-d') . '.csv', [
            'Product', 'Description', 'SKU', 'Size', 'Colour', 'Price', 'GST %', 'Stock', 'Active',
        ], $rows);
    }

    /** Saves one product from the expandable row. Answers with JSON (the page updates itself without reloading). */
    public function save(): void
    {
        header('Content-Type: application/json');

        $id     = (int) ($_POST['id'] ?? 0);
        $name   = trim((string) ($_POST['name'] ?? ''));
        $desc   = trim((string) ($_POST['description'] ?? ''));
        $title  = trim((string) ($_POST['meta_title'] ?? ''));
        $meta   = trim((string) ($_POST['meta_description'] ?? ''));
        $handle = Seo::handle((string) ($_POST['handle'] ?? ''));
        $active = !empty($_POST['is_active']) ? 1 : 0;
        $errors = [];

        if ($name === '' || mb_strlen($name) > 200) {
            $errors['name'] = 'Enter a product name (up to 200 characters).';
        }
        if (mb_strlen($title) > Seo::TITLE_MAX) {
            $errors['meta_title'] = Seo::check($title, 'title')['message'];
        }
        if (mb_strlen($meta) > Seo::DESC_MAX) {
            $errors['meta_description'] = Seo::check($meta, 'description')['message'];
        }
        if (mb_strlen($desc) > 20000) {
            $errors['description'] = 'The description is too long.';
        }

        $db   = getConnection();
        $find = $db->prepare('SELECT 1 FROM products WHERE id = ?');
        $find->execute([$id]);

        if (!$find->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'errors' => ['name' => 'That product no longer exists.']]);
            return;
        }
        if ($errors) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'errors' => $errors]);
            return;
        }

        $before = ProductPush::snapshot($db, $id);

        $db->prepare(
            'UPDATE products SET name = ?, description = ?, handle = ?, meta_title = ?, meta_description = ?, is_active = ? WHERE id = ?'
        )->execute([$name, $desc, $handle ?: null, $title ?: null, $meta ?: null, $active, $id]);

        ProductPush::queueIfChanged($db, $id, $before);

        logActivity('product_updated', 'product', $id, mb_substr($name, 0, 100));

        echo json_encode([
            'ok' => true, 'name' => $name, 'handle' => $handle, 'active' => (bool) $active,
            'score' => Seo::score($title, $meta), 'issues' => Seo::issues($title, $meta),
        ]);
    }

    /** "Retry now" on the Products page banner. */
    public function shopifyPush(): void
    {
        if (!ProductPush::enabled()) {
            flash('danger', 'Sending product text to Shopify is off, or Shopify is not connected (Settings).');
            redirect('/products');
        }

        @set_time_limit(120);
        $result = ProductPush::flush(getConnection(), true);
        flash($result['failed'] ? 'danger' : 'success', 'Shopify products: ' . $result['message']);
        redirect(backTo('/products'));
    }

    /** Fills every EMPTY meta title / description from the product name and description. Existing text is never touched. */
    public function seoAutofill(): void
    {
        $db      = getConnection();
        $company = require ROOT_PATH . '/config/company.php';
        $store   = (string) ($company['name'] ?? '');

        $rows = $db->query(
            "SELECT id, name, description, meta_title, meta_description FROM products
             WHERE COALESCE(meta_title, '') = '' OR COALESCE(meta_description, '') = ''"
        )->fetchAll();

        $update = $db->prepare('UPDATE products SET meta_title = ?, meta_description = ? WHERE id = ?');
        $filled = 0;

        $db->beginTransaction();
        foreach ($rows as $row) {
            $title = (string) $row['meta_title'] !== '' ? $row['meta_title'] : Seo::suggestTitle($row['name'], $store);
            $desc  = (string) $row['meta_description'] !== '' ? $row['meta_description'] : Seo::suggestDescription((string) $row['description'], $row['name'], $store);
            $update->execute([$title, $desc, $row['id']]);
            ProductPush::queueIfChanged($db, (int) $row['id'], $row);
            $filled++;
        }
        $db->commit();

        logActivity('seo_autofill', 'product', null, "$filled product(s)");
        flash($filled ? 'success' : 'info', $filled ? "Drafted meta titles and descriptions for $filled product(s). Open a row to review or improve them." : 'Every product already has a meta title and description.');
        redirect(backTo('/products'));
    }

    /** Products as a spreadsheet for editing meta titles and descriptions (re-import with "SEO CSV > Import"). */
    public function seoExport(): void
    {
        logActivity('export', 'products', null, 'seo');
        $rows = getConnection()->query(
            'SELECT name, handle, meta_title, meta_description, description FROM products ORDER BY name'
        )->fetchAll(PDO::FETCH_NUM);

        csvDownload('product-seo-' . date('Y-m-d') . '.csv', ['product_name', 'handle', 'meta_title', 'meta_description', 'description'], $rows);
    }
}
