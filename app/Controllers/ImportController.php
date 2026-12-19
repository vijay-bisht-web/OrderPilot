<?php

require_once __DIR__ . '/../Services/OrderService.php';

/**
 * Bulk upload of products, customers and orders from CSV files.
 * A file is imported all-or-nothing: if any row has a problem, nothing is saved
 * and the page lists every problem so the file can be fixed and uploaded again.
 */
class ImportController
{
    private const TEMPLATES = [
        'products' => [
            'header' => ['product_name', 'description', 'sku', 'size', 'colour', 'price', 'stock', 'gst_percent'],
            'sample' => ['Romper', 'Cotton romper', 'ROMP-BLU-0-3', '0-3m', 'Blue', '799', '10', '5'],
        ],
        'customers' => [
            'header' => ['name', 'phone', 'email', 'address', 'city', 'state', 'pincode'],
            'sample' => ['Himanshu', '7717661385', '', 'Gali no. 7, Tajpur road', 'Ludhiana', 'Punjab', '141007'],
        ],
        'inventory' => [
            'header' => ['sku', 'quantity', 'mode'],
            'sample' => ['ROMP-BLU-0-3', '10', 'add'],   // mode: set (default), add or remove
        ],
        'seo' => [
            'header' => ['product_name', 'handle', 'meta_title', 'meta_description', 'description'],
            'sample' => ['Romper', 'cotton-romper', 'Cotton Romper for Babies | BabyZone', 'Soft, breathable cotton romper for newborns and babies. Easy snaps, gentle on skin. Free delivery over Rs 999.', ''],
        ],
        'orders' => [
            'header' => ['order_ref', 'customer_phone', 'sku', 'quantity', 'payment_method', 'shipping_charge', 'discount'],
            'sample' => ['A1', '7717661385', 'ROMP-BLU-0-3', '2', 'cod', '70', '0'],
        ],
    ];

    public function template(): void
    {
        $type = $_GET['type'] ?? '';

        if (!isset(self::TEMPLATES[$type])) {
            http_response_code(404);
            exit('Unknown template');
        }

        csvDownload($type . '-template.csv', self::TEMPLATES[$type]['header'], [self::TEMPLATES[$type]['sample']]);
    }

    public function upload(): void
    {
        checkCsrf();

        $type = $_POST['type'] ?? '';

        if (!isset(self::TEMPLATES[$type])) {
            http_response_code(400);
            exit('Unknown import type');
        }

        // Go back to the page the upload came from (products, customers or orders)
        $backTo = $type === 'seo' ? '/products' : '/' . $type;

        $required = match ($type) {
            'products'  => ['product_name', 'sku', 'price', 'stock'],
            'customers' => ['name', 'phone'],
            'orders'    => ['order_ref', 'customer_phone', 'sku', 'quantity'],
            'inventory' => ['sku', 'quantity'],
            'seo'       => ['product_name'],
        };

        [$rows, $problem] = csvRead($_FILES['file'] ?? [], $required);

        if ($problem !== '') {
            flash('danger', $problem);
            header('Location: ' . $backTo);
            exit;
        }

        $db     = getConnection();
        $errors = [];

        $db->beginTransaction();

        try {
            $message = match ($type) {
                'products'  => $this->products($db, $rows, $errors),
                'customers' => $this->customers($db, $rows, $errors),
                'orders'    => $this->orders($db, $rows, $errors),
                'inventory' => $this->inventory($db, $rows, $errors),
                'seo'       => $this->seo($db, $rows, $errors),
            };
        } catch (Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }

        if ($errors) {
            $db->rollBack();
            $_SESSION['import_errors'] = array_slice($errors, 0, 100);
            flash('danger', 'Nothing was imported: ' . count($errors) . ' problem(s) found. Fix them and upload the file again.');
        } else {
            $db->commit();
            logActivity('import', $type, null, $message);
            flash('success', $message);
        }

        header('Location: ' . $backTo);
        exit;
    }

    private function products(PDO $db, array $rows, array &$errors): string
    {
        $findProduct = $db->prepare('SELECT id FROM products WHERE name = ? LIMIT 1');
        $addProduct  = $db->prepare('INSERT INTO products (name, description) VALUES (?, ?)');
        $skuExists   = $db->prepare('SELECT 1 FROM product_variants WHERE sku = ?');
        $addVariant  = $db->prepare(
            'INSERT INTO product_variants (product_id, sku, size, colour, price, gst_percent, stock)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        $productIds = [];
        $seenSkus   = [];
        $newProducts = 0;
        $variants    = 0;

        foreach ($rows as $line => $row) {
            $name  = $row['product_name'];
            $sku   = $row['sku'];
            $price = filter_var($row['price'], FILTER_VALIDATE_FLOAT);
            $stock = filter_var($row['stock'], FILTER_VALIDATE_INT);
            $gst   = filter_var(($row['gst_percent'] ?? '') ?: '0', FILTER_VALIDATE_FLOAT);

            if ($name === '' || $sku === '') {
                $errors[] = "Line $line: product_name and sku are required.";
            } elseif ($price === false || $price < 0) {
                $errors[] = "Line $line: price must be a number, for example 799.";
            } elseif ($stock === false || $stock < 0) {
                $errors[] = "Line $line: stock must be a whole number.";
            } elseif ($gst === false || $gst < 0 || $gst > 100) {
                $errors[] = "Line $line: gst_percent must be between 0 and 100.";
            } elseif (isset($seenSkus[strtolower($sku)])) {
                $errors[] = "Line $line: SKU $sku appears twice in the file.";
            } else {
                $skuExists->execute([$sku]);

                if ($skuExists->fetchColumn()) {
                    $errors[] = "Line $line: SKU $sku already exists.";
                    continue;
                }

                $seenSkus[strtolower($sku)] = true;
                $key = strtolower($name);

                if (!isset($productIds[$key])) {
                    $findProduct->execute([$name]);
                    $productId = $findProduct->fetchColumn();

                    if (!$productId) {
                        $addProduct->execute([$name, $row['description'] ?? '']);
                        $productId = $db->lastInsertId();
                        $newProducts++;
                    }

                    $productIds[$key] = (int) $productId;
                }

                $addVariant->execute([$productIds[$key], $sku, $row['size'] ?? '', $row['colour'] ?? '', $price, $gst, $stock]);
                InventoryService::log($db, (int) $db->lastInsertId(), $stock, 'initial');
                $variants++;
            }
        }

        return "Imported $variants variant(s) and $newProducts new product(s).";
    }

    /** Sets, adds or removes stock by SKU. All-or-nothing; one ledger batch so it can be undone. */
    private function inventory(PDO $db, array $rows, array &$errors): string
    {
        $find  = $db->prepare('SELECT id FROM product_variants WHERE sku = ?');
        $batch = InventoryService::newBatch();
        $seen  = [];
        $plan  = [];

        foreach ($rows as $line => $row) {
            $sku  = $row['sku'];
            $qty  = filter_var($row['quantity'], FILTER_VALIDATE_INT);
            $mode = strtolower(($row['mode'] ?? '') ?: 'set');

            if ($sku === '') {
                $errors[] = "Line $line: sku is required.";
            } elseif ($qty === false || $qty < 0 || $qty > 9999999) {
                $errors[] = "Line $line: quantity must be a whole number (0 or more).";
            } elseif (!in_array($mode, ['set', 'add', 'remove'], true)) {
                $errors[] = "Line $line: mode must be set, add or remove (or empty for set).";
            } elseif ($mode !== 'set' && $qty < 1) {
                $errors[] = "Line $line: quantity must be above zero for $mode.";
            } elseif (isset($seen[strtolower($sku)])) {
                $errors[] = "Line $line: SKU $sku appears twice in the file.";
            } else {
                $find->execute([$sku]);
                $id = $find->fetchColumn();

                if (!$id) {
                    $errors[] = "Line $line: SKU $sku does not exist. Add it under Products first.";
                    continue;
                }

                $seen[strtolower($sku)] = true;
                $plan[] = [(int) $id, $mode, $qty];
            }
        }

        if ($errors) {
            return '';
        }

        $changed = 0;
        foreach ($plan as [$id, $mode, $qty]) {
            $result = match ($mode) {
                'add'    => InventoryService::adjust($db, $id, $qty, 'import', ['batch' => $batch]),
                'remove' => InventoryService::adjust($db, $id, -$qty, 'import', ['batch' => $batch]),
                default  => InventoryService::set($db, $id, $qty, 'import', ['batch' => $batch]),
            };
            $changed += $result['before'] !== $result['after'] ? 1 : 0;
        }

        if ($changed) {
            $_SESSION['inv_undo'] = ['batch' => $batch, 'count' => $changed, 'label' => "CSV import changed $changed variant" . ($changed === 1 ? '' : 's'), 'at' => time()];
        }

        return "Stock updated for $changed variant(s)" . (count($plan) - $changed ? ' (' . (count($plan) - $changed) . ' already had that stock)' : '') . '.';
    }

    /** Updates handle, meta title/description and description of EXISTING products by name. Empty cells leave a value unchanged. */
    private function seo(PDO $db, array $rows, array &$errors): string
    {
        $find   = $db->prepare('SELECT id FROM products WHERE name = ? LIMIT 1');
        $seen   = [];
        $plan   = [];

        foreach ($rows as $line => $row) {
            $name   = $row['product_name'];
            $title  = trim($row['meta_title'] ?? '');
            $meta   = trim($row['meta_description'] ?? '');
            $handle = trim($row['handle'] ?? '');

            if ($name === '') {
                $errors[] = "Line $line: product_name is required.";
                continue;
            }
            if (isset($seen[strtolower($name)])) {
                $errors[] = "Line $line: the product $name appears twice in the file.";
                continue;
            }
            $seen[strtolower($name)] = true;

            if (mb_strlen($title) > Seo::TITLE_MAX) {
                $errors[] = "Line $line: meta_title is " . mb_strlen($title) . ' characters; the limit is ' . Seo::TITLE_MAX . '.';
            }
            if (mb_strlen($meta) > Seo::DESC_MAX) {
                $errors[] = "Line $line: meta_description is " . mb_strlen($meta) . ' characters; the limit is ' . Seo::DESC_MAX . '.';
            }

            $find->execute([$name]);
            $id = $find->fetchColumn();

            if (!$id) {
                $errors[] = "Line $line: no product named $name. Names must match exactly.";
                continue;
            }

            $plan[] = [(int) $id, $handle !== '' ? Seo::handle($handle) : null, $title ?: null, $meta ?: null, trim($row['description'] ?? '') ?: null];
        }

        if ($errors) {
            return '';
        }

        $update = $db->prepare(
            'UPDATE products SET handle = COALESCE(?, handle), meta_title = COALESCE(?, meta_title),
                meta_description = COALESCE(?, meta_description), description = COALESCE(?, description) WHERE id = ?'
        );
        foreach ($plan as [$id, $handle, $title, $meta, $desc]) {
            $before = ProductPush::snapshot($db, $id);
            $update->execute([$handle, $title, $meta, $desc, $id]);
            ProductPush::queueIfChanged($db, $id, $before);
        }

        return 'Updated the SEO details of ' . count($plan) . ' product(s).';
    }

    private function customers(PDO $db, array $rows, array &$errors): string
    {
        $add = $db->prepare(
            'INSERT INTO customers (name, phone, email, address, city, state, pincode)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        // Customers are matched by the last 10 digits of the phone number
        $known = [];
        foreach ($db->query('SELECT phone FROM customers')->fetchAll(PDO::FETCH_COLUMN) as $phone) {
            $known[self::phoneKey($phone)] = true;
        }

        $added   = 0;
        $skipped = 0;

        foreach ($rows as $line => $row) {
            $key = self::phoneKey($row['phone']);

            if ($row['name'] === '' || strlen($key) < 10) {
                $errors[] = "Line $line: name and a phone number with at least 10 digits are required.";
            } elseif (($row['email'] ?? '') !== '' && !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = "Line $line: the email is not valid.";
            } elseif (($row['pincode'] ?? '') !== '' && !preg_match('/^\d{6}$/', $row['pincode'])) {
                $errors[] = "Line $line: pincode must be 6 digits.";
            } elseif (isset($known[$key])) {
                $skipped++;
            } else {
                $known[$key] = true;
                $add->execute([
                    $row['name'], $row['phone'], $row['email'] ?? '', $row['address'] ?? '',
                    $row['city'] ?? '', $row['state'] ?? '', $row['pincode'] ?? '',
                ]);
                $added++;
            }
        }

        return "Imported $added customer(s)." . ($skipped ? " Skipped $skipped whose phone number already exists." : '');
    }

    /** One CSV row per product in an order; rows with the same order_ref become one order. */
    private function orders(PDO $db, array $rows, array &$errors): string
    {
        $customers = [];
        foreach ($db->query('SELECT * FROM customers ORDER BY id DESC')->fetchAll() as $customer) {
            $customers[self::phoneKey($customer['phone'])] = $customer; // oldest customer wins
        }

        $variants = [];
        foreach ($db->query('SELECT id, sku FROM product_variants')->fetchAll() as $variant) {
            $variants[strtolower($variant['sku'])] = (int) $variant['id'];
        }

        $groups = [];
        foreach ($rows as $line => $row) {
            $groups[$row['order_ref']][$line] = $row;
        }

        $created = 0;

        foreach ($groups as $reference => $lines) {
            $firstLine = array_key_first($lines);
            $first     = $lines[$firstLine];

            $customer = $customers[self::phoneKey($first['customer_phone'])] ?? null;
            $method   = strtolower($first['payment_method'] ?? '') ?: 'cod';
            $shipping = filter_var(($first['shipping_charge'] ?? '') ?: '0', FILTER_VALIDATE_FLOAT);
            $discount = filter_var(($first['discount'] ?? '') ?: '0', FILTER_VALIDATE_FLOAT);

            $orderLines = [];
            $problem    = '';

            if ($reference === '') {
                $problem = 'order_ref is required.';
            } elseif (!$customer) {
                $problem = "no customer has the phone number {$first['customer_phone']}. Import customers first.";
            } elseif (!in_array($method, ['cod', 'prepaid'], true)) {
                $problem = 'payment_method must be cod or prepaid.';
            } elseif ($shipping === false || $shipping < 0 || $discount === false || $discount < 0) {
                $problem = 'shipping_charge and discount must be numbers.';
            } else {
                foreach ($lines as $line => $row) {
                    $quantity  = filter_var($row['quantity'], FILTER_VALIDATE_INT);
                    $variantId = $variants[strtolower($row['sku'])] ?? null;

                    if (!$variantId) {
                        $problem = "line $line: unknown SKU {$row['sku']}.";
                        break;
                    }

                    if ($quantity === false || $quantity < 1) {
                        $problem = "line $line: quantity must be a whole number, 1 or more.";
                        break;
                    }

                    $orderLines[] = ['variant_id' => $variantId, 'quantity' => $quantity];
                }
            }

            if ($problem === '') {
                // A savepoint lets one bad order be undone without disturbing the earlier ones
                $db->exec('SAVEPOINT one_order');

                try {
                    OrderService::create($db, $customer, $orderLines, $method, $shipping, $discount);
                    $db->exec('RELEASE SAVEPOINT one_order');
                    $created++;
                    continue;
                } catch (InvalidArgumentException $exception) {
                    $db->exec('ROLLBACK TO SAVEPOINT one_order');
                    $problem = lcfirst($exception->getMessage());
                }
            }

            $errors[] = "Order $reference (line $firstLine): $problem";
        }

        return "Imported $created order(s). Stock was reduced for each.";
    }

    private static function phoneKey(string $phone): string
    {
        return substr(preg_replace('/\D/', '', $phone), -10);
    }

}
