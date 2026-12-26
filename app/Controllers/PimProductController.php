<?php

/** Adding and editing products and pictures, and making printable catalogues. */
final class PimProductController
{
    private function db(): PDO
    {
        $db = getConnection();
        Marketplace::ensureSchema($db);

        return $db;
    }

    private function id(mixed $value): int
    {
        return (int) filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    }

    private function productExists(PDO $db, int $id): bool
    {
        $statement = $db->prepare('SELECT 1 FROM products WHERE id = ?');
        $statement->execute([$id]);

        return (bool) $statement->fetchColumn();
    }

    public function create(): void
    {
        $this->db();
        view('pim/workspace', ['section' => 'new-product']);
    }

    public function store(): void
    {
        $db = $this->db();
        $rows = is_array($_POST['variants'] ?? null) ? array_slice($_POST['variants'], 0, 100) : [];
        [$id, $error] = PimProducts::create($db, (string) ($_POST['name'] ?? ''), (string) ($_POST['description'] ?? ''), $rows);

        if ($error !== '') {
            jsonResponse(['ok' => false, 'error' => $error], 422);
        }

        logActivity('product_created', 'product', $id);
        jsonResponse(['ok' => true, 'id' => $id]);
    }

    public function update(): void
    {
        $db = $this->db();
        $id = $this->id($_POST['id'] ?? 0);

        if (!$this->productExists($db, $id)) {
            redirect('/pim/catalogue');
        }

        $error = PimProducts::update($db, $id, $_POST);
        if ($error === '') {
            logActivity('product_updated', 'product', $id);
        }
        flash($error === '' ? 'success' : 'danger', $error === '' ? 'Product saved.' : $error);
        redirect('/pim/product?id=' . $id);
    }

    public function addVariant(): void
    {
        $db = $this->db();
        $id = $this->id($_POST['id'] ?? 0);

        if (!$this->productExists($db, $id)) {
            redirect('/pim/catalogue');
        }

        $error = PimProducts::addVariant($db, $id, $_POST);
        if ($error === '') {
            logActivity('variant_created', 'product', $id);
        }
        flash($error === '' ? 'success' : 'danger', $error === '' ? 'Variant added.' : $error);
        redirect('/pim/product?id=' . $id);
    }

    public function upload(): void
    {
        $db = $this->db();
        $id = $this->id($_POST['id'] ?? 0);
        $file = $_FILES['image'] ?? null;

        if (!$this->productExists($db, $id)) {
            jsonResponse(['ok' => false, 'error' => 'That product no longer exists.'], 404);
        }
        if (!$file || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            jsonResponse(['ok' => false, 'error' => 'The picture did not arrive. Try a smaller one.'], 422);
        }

        try {
            PimImages::add($db, $id, $file['tmp_name']);
        } catch (Throwable $exception) {
            jsonResponse(['ok' => false, 'error' => $exception->getMessage()], 422);
        }

        logActivity('product_image_added', 'product', $id);
        jsonResponse(['ok' => true]);
    }

    public function imageAction(): void
    {
        $db = $this->db();
        $image = PimImages::find($db, $this->id($_POST['image_id'] ?? 0));

        if (!$image) {
            redirect('/pim/catalogue');
        }

        try {
            if (($_POST['do'] ?? '') === 'delete') {
                PimImages::delete($db, $image);
                logActivity('product_image_removed', 'product', (int) $image['product_id']);
            } else {
                PimImages::makeMain($db, $image);
            }
        } catch (Throwable $exception) {
            flash('danger', $exception->getMessage());
        }

        redirect('/pim/product?id=' . (int) $image['product_id']);
    }

    /** Serves one uploaded picture to a logged-in admin. */
    public function image(): void
    {
        $image = PimImages::find($this->db(), $this->id($_GET['id'] ?? 0));

        if ($image && $image['storage'] === 'r2' && ($r2 = R2Storage::active())) {
            header('Location: ' . $r2->presignGet($image['file_key'], 3600));
            exit;
        }

        $path = $image ? PimImages::folder() . '/' . $image['file_key'] : '';
        if ($path === '' || !is_file($path)) {
            http_response_code(404);
            exit;
        }

        header('Content-Type: ' . (getimagesize($path)['mime'] ?? 'application/octet-stream'));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=86400');
        header_remove('Pragma');
        readfile($path);
        exit;
    }

    public function maker(): void
    {
        $db = $this->db();
        $products = $db->query(
            'SELECT p.id, p.name, p.image_url, MIN(v.price) AS price FROM products p LEFT JOIN product_variants v ON v.product_id = p.id
             WHERE p.is_active = 1 GROUP BY p.id ORDER BY p.id DESC LIMIT 500'
        )->fetchAll();
        view('pim/workspace', ['section' => 'maker', 'products' => $products]);
    }

    /** A clean page to print or save as PDF. */
    public function sheet(): void
    {
        $db = $this->db();
        $ids = is_array($_GET['ids'] ?? null) ? array_slice(array_values(array_filter(array_map([$this, 'id'], $_GET['ids']))), 0, 200) : [];

        if (!$ids) {
            flash('danger', 'Tick at least one product for the catalogue.');
            redirect('/pim/make-catalogue');
        }

        $in = implode(',', array_fill(0, count($ids), '?'));
        $statement = $db->prepare("SELECT id, name, description, image_url FROM products WHERE id IN ($in) ORDER BY name");
        $statement->execute($ids);
        $products = $statement->fetchAll();

        $variants = [];
        $statement = $db->prepare("SELECT product_id, sku, size, colour, price FROM product_variants WHERE product_id IN ($in) ORDER BY id");
        $statement->execute($ids);
        foreach ($statement->fetchAll() as $row) {
            $variants[$row['product_id']][] = $row;
        }

        $company = is_string($_GET['company'] ?? null) && isset(Marketplace::COMPANIES[$_GET['company']]) ? Marketplace::COMPANIES[$_GET['company']] : (string) reset(Marketplace::COMPANIES);
        $title = mb_substr(trim(is_string($_GET['title'] ?? null) ? $_GET['title'] : ''), 0, 80) ?: 'Product catalogue';
        $theme = is_string($_GET['theme'] ?? null) && isset(Palettes::ALL[$_GET['theme']]) ? $_GET['theme'] : 'champagne-gold';
        $prices = !empty($_GET['prices']);

        require ROOT_PATH . '/app/Views/pim/sheet.php';
    }
}
