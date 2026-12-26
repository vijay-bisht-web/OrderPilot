<?php

/** Creating and editing products from the PIM. They are the same products OrderPilot sells. */
final class PimProducts
{
    /** Cleans one variant row. Returns [variant, error]. */
    public static function variant(array $in): array
    {
        $text  = static fn (string $key, int $max): string => mb_substr(trim(is_string($in[$key] ?? null) ? $in[$key] : ''), 0, $max);
        $sku   = $text('sku', 100);
        $price = filter_var($in['price'] ?? '', FILTER_VALIDATE_FLOAT);
        $stock = filter_var(($in['stock'] ?? '') === '' ? 0 : $in['stock'], FILTER_VALIDATE_INT);
        $gst   = filter_var(($in['gst_percent'] ?? '') === '' ? 0 : $in['gst_percent'], FILTER_VALIDATE_FLOAT);

        if ($sku === '') {
            return [null, 'Every variant needs a SKU.'];
        }
        if ($price === false || $price < 0 || $price > 99999999) {
            return [null, "Enter a price for SKU $sku."];
        }
        if ($stock === false || $stock < 0) {
            return [null, "Stock for SKU $sku must be 0 or more."];
        }
        if ($gst === false || $gst < 0 || $gst > 100) {
            return [null, "GST % for SKU $sku must be between 0 and 100."];
        }

        return [['sku' => $sku, 'size' => $text('size', 50), 'colour' => $text('colour', 50), 'price' => $price, 'stock' => $stock, 'gst' => $gst], ''];
    }

    private static function insertVariant(PDO $db, int $productId, array $v): void
    {
        $db->prepare('INSERT INTO product_variants (product_id, sku, size, colour, price, gst_percent, stock) VALUES (?, ?, ?, ?, ?, ?, ?)')
           ->execute([$productId, $v['sku'], $v['size'], $v['colour'], $v['price'], $v['gst'], $v['stock']]);
        InventoryService::log($db, (int) $db->lastInsertId(), $v['stock'], 'initial');
    }

    /** New product with at least one variant; all or nothing. Returns [id, error]. */
    public static function create(PDO $db, string $name, string $description, array $rows): array
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 200) {
            return [0, 'Enter a product name (up to 200 characters).'];
        }
        if (mb_strlen($description) > 20000) {
            return [0, 'The description is too long.'];
        }

        $variants = [];
        foreach ($rows as $row) {
            if (!is_array($row) || trim(implode('', array_filter($row, 'is_string'))) === '') {
                continue;
            }
            [$variant, $error] = self::variant($row);
            if ($error !== '') {
                return [0, $error];
            }
            $variants[] = $variant;
        }
        if (!$variants) {
            return [0, 'Add at least one variant with a SKU and price.'];
        }

        // a savepoint keeps "all or nothing" when the caller already has a transaction open
        $outer = $db->inTransaction();
        $outer ? $db->exec('SAVEPOINT pim_product') : $db->beginTransaction();
        try {
            $db->prepare('INSERT INTO products (name, description) VALUES (?, ?)')->execute([$name, trim($description)]);
            $id = (int) $db->lastInsertId();
            foreach ($variants as $variant) {
                self::insertVariant($db, $id, $variant);
            }
            $outer ? $db->exec('RELEASE SAVEPOINT pim_product') : $db->commit();
        } catch (PDOException $exception) {
            $outer ? $db->exec('ROLLBACK TO SAVEPOINT pim_product') : $db->rollBack();
            if ($exception->getCode() !== '23000') {
                throw $exception;
            }

            return [0, 'One of these SKUs is already used. Every SKU must be different.'];
        }

        return [$id, ''];
    }

    public static function addVariant(PDO $db, int $productId, array $row): string
    {
        [$variant, $error] = self::variant($row);
        if ($error !== '') {
            return $error;
        }

        try {
            self::insertVariant($db, $productId, $variant);
        } catch (PDOException $exception) {
            if ($exception->getCode() !== '23000') {
                throw $exception;
            }

            return 'That SKU is already used.';
        }

        return '';
    }

    /** Saves name, description and search text. Changes are queued for Shopify the same way as in OrderPilot. */
    public static function update(PDO $db, int $id, array $in): string
    {
        $text   = static fn (string $key): string => trim(is_string($in[$key] ?? null) ? $in[$key] : '');
        $name   = $text('name');
        $title  = $text('meta_title');
        $meta   = $text('meta_description');
        $handle = Seo::handle($text('handle'));

        if ($name === '' || mb_strlen($name) > 200) {
            return 'Enter a product name (up to 200 characters).';
        }
        if (mb_strlen($title) > Seo::TITLE_MAX || mb_strlen($meta) > Seo::DESC_MAX || mb_strlen($text('description')) > 20000) {
            return 'The description, SEO title or SEO description is too long.';
        }

        $before = ProductPush::snapshot($db, $id);
        $db->prepare('UPDATE products SET name = ?, description = ?, handle = ?, meta_title = ?, meta_description = ?, is_active = ? WHERE id = ?')
           ->execute([$name, $text('description'), $handle ?: null, $title ?: null, $meta ?: null, empty($in['is_active']) ? 0 : 1, $id]);
        ProductPush::queueIfChanged($db, $id, $before);

        return '';
    }
}
