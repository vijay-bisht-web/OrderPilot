<?php

class ProductController
{
    public function index(string $error = ''): void
    {
        $products = getConnection()->query(
            'SELECT p.id, p.name, p.description, COUNT(v.id) AS variants
             FROM products p
             LEFT JOIN product_variants v ON v.product_id = p.id
             GROUP BY p.id
             ORDER BY p.id DESC'
        )->fetchAll();

        ob_start();
        require __DIR__ . '/../Views/products.php';
        $content = ob_get_clean();

        require __DIR__ . '/../Views/layouts/main.php';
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
}
