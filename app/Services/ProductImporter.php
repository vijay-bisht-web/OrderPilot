<?php

/**
 * Copies a store's product list into OrderPilot: products, variants (by SKU), prices, stock and SEO text.
 *
 * Rules: a SKU already here is never duplicated and its price and GST % are left alone;
 * new SKUs are created with GST 0 % (set it afterwards); stock is copied only for new SKUs,
 * or for existing ones when asked, and every stock change is written to the stock history (batch, so it can be undone);
 * SEO title, description and handle only fill blanks. Archived store products and variants without a SKU are skipped.
 */
class ProductImporter
{
    /** @return array{created: int, updated: int, unchanged: int, skipped: int, products: int, truncated: int, message: string} */
    public static function fromStore(PDO $db, iterable $products, bool $updateStock): array
    {
        $r     = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'products' => 0, 'truncated' => 0, 'message' => ''];
        $batch = InventoryService::newBatch();

        $findVariant = $db->prepare('SELECT id, product_id, stock FROM product_variants WHERE sku = ?');
        $findByHandle = $db->prepare("SELECT id FROM products WHERE handle = ? AND handle <> '' LIMIT 1");
        $findByName   = $db->prepare('SELECT id FROM products WHERE name = ? LIMIT 1');

        foreach ($products as $p) {
            if ($p['archived'] || $p['name'] === '') {
                continue;
            }

            if ($p['truncated']) {
                $r['truncated']++;
            }

            $db->beginTransaction();

            try {
                $productId = 0;
                $touched   = false;

                foreach ($p['variants'] as $v) {
                    if ($v['sku'] === '') {
                        $r['skipped']++;
                        continue;
                    }

                    $findVariant->execute([$v['sku']]);
                    $have = $findVariant->fetch();

                    if ($have) {
                        $productId = (int) $have['product_id'];
                        $touched   = true;

                        if ($updateStock && (int) $have['stock'] !== $v['stock']) {
                            InventoryService::set($db, (int) $have['id'], $v['stock'], 'shopify', ['batch' => $batch, 'note' => 'Copied from store']);
                            $r['updated']++;
                        } else {
                            $r['unchanged']++;
                        }
                        continue;
                    }

                    if ($productId === 0) {
                        $findByHandle->execute([$p['handle']]);
                        $productId = (int) $findByHandle->fetchColumn();

                        if ($productId === 0) {
                            $findByName->execute([$p['name']]);
                            $productId = (int) $findByName->fetchColumn();
                        }

                        if ($productId === 0) {
                            $db->prepare('INSERT INTO products (name, description, handle, meta_title, meta_description, is_active) VALUES (?, ?, ?, ?, ?, ?)')
                               ->execute([$p['name'], $p['description'], $p['handle'] ?: null, $p['meta_title'] ?: null, $p['meta_description'] ?: null, $p['active'] ? 1 : 0]);
                            $productId = (int) $db->lastInsertId();
                            $r['products']++;
                        }
                    }

                    $db->prepare('INSERT INTO product_variants (product_id, sku, size, colour, price, gst_percent, stock) VALUES (?, ?, ?, ?, ?, 0, ?)')
                       ->execute([$productId, $v['sku'], $v['size'], $v['colour'], $v['price'], $v['stock']]);
                    InventoryService::log($db, (int) $db->lastInsertId(), $v['stock'], 'shopify', ['batch' => $batch, 'note' => 'Copied from store']);
                    $r['created']++;
                    $touched = true;
                }

                if ($touched && $productId) {
                    // Only fill what is empty here; never overwrite text edited in OrderPilot
                    $db->prepare(
                        "UPDATE products SET
                            handle = IF(handle IS NULL OR handle = '', ?, handle),
                            meta_title = IF(meta_title IS NULL OR meta_title = '', ?, meta_title),
                            meta_description = IF(meta_description IS NULL OR meta_description = '', ?, meta_description)
                         WHERE id = ?"
                    )->execute([$p['handle'] ?: null, $p['meta_title'] ?: null, $p['meta_description'] ?: null, $productId]);
                }

                $db->commit();
            } catch (Throwable $exception) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                throw $exception;
            }
        }

        $r['message'] = sprintf(
            '%d new variant(s) in %d new product(s), %d stock count(s) updated, %d already here, %d skipped (no SKU).',
            $r['created'], $r['products'], $r['updated'], $r['unchanged'], $r['skipped']
        );

        if ($r['truncated']) {
            $r['message'] .= ' ' . $r['truncated'] . ' product(s) have more than 50 variants; only the first 50 were read.';
        }

        return $r;
    }
}
