<?php

/**
 * Copies a store's product list into OrderPilot: products, variants, prices, stock and SEO text.
 *
 * Variants are matched by their Shopify ID first, then by SKU. A variant with no SKU in the store is still imported,
 * with the code SHOP-<Shopify id> (set a real SKU in Shopify any time; the next import keeps the link by ID).
 * A SKU that two store variants share keeps the SKU on the first and gets SKU-<id> on the second.
 *
 * Rules: a SKU already here is never duplicated and its price and GST % are left alone;
 * new SKUs are created with GST 0 % (set it afterwards); stock is copied only for new SKUs,
 * or for existing ones when asked, and every stock change is written to the stock history (batch, so it can be undone);
 * SEO title, description and handle only fill blanks. Archived store products are skipped.
 */
class ProductImporter
{
    /** @return array{created: int, updated: int, unchanged: int, skipped: int, placeholder: int, shared: int, products: int, truncated: int, message: string} */
    public static function fromStore(PDO $db, iterable $products, bool $updateStock): array
    {
        $r     = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'placeholder' => 0, 'shared' => 0, 'products' => 0, 'truncated' => 0, 'message' => ''];
        $batch = InventoryService::newBatch();
        Marketplace::ensureSchema($db);   // product pictures need the image column

        $findVariant = $db->prepare('SELECT id, sku, product_id, stock, shopify_variant_id FROM product_variants WHERE sku = ?');
        $findById    = $db->prepare('SELECT id, sku, product_id, stock, shopify_variant_id FROM product_variants WHERE shopify_variant_id = ? LIMIT 1');
        $link        = $db->prepare('UPDATE product_variants SET shopify_variant_id = COALESCE(shopify_variant_id, ?), shopify_item_id = COALESCE(shopify_item_id, ?) WHERE id = ?');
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
                    $vid    = (int) ($v['shopify_variant_id'] ?? 0);
                    $iid    = (int) ($v['shopify_item_id'] ?? 0);
                    $have   = false;
                    $shared = false;

                    if ($vid) {
                        $findById->execute([$vid]);
                        $have = $findById->fetch();
                    }

                    if (!$have && $v['sku'] !== '') {
                        $findVariant->execute([$v['sku']]);
                        $row = $findVariant->fetch();

                        if ($row && (!$vid || $row['shopify_variant_id'] === null || (int) $row['shopify_variant_id'] === $vid)) {
                            $have = $row;
                        } elseif ($row) {
                            $shared = true;   // the same SKU belongs to another Shopify variant
                        }
                    }

                    if (!$have && $v['sku'] === '' && !$vid) {
                        $r['skipped']++;
                        continue;
                    }

                    if ($have) {
                        $productId = (int) $have['product_id'];
                        $touched   = true;

                        if ($vid) {
                            $link->execute([$vid, $iid ?: null, $have['id']]);
                        }

                        // a real SKU was added in Shopify later: replace our SHOP-... code (unless the SKU is already taken here)
                        if ($v['sku'] !== '' && str_starts_with((string) $have['sku'], 'SHOP-') && $have['sku'] !== $v['sku']) {
                            $taken = $db->prepare('SELECT COUNT(*) FROM product_variants WHERE sku = ?');
                            $taken->execute([$v['sku']]);

                            if ((int) $taken->fetchColumn() === 0) {
                                $db->prepare('UPDATE product_variants SET sku = ? WHERE id = ?')->execute([mb_substr($v['sku'], 0, 100), $have['id']]);
                            }
                        }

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
                            $db->prepare('INSERT INTO products (name, description, handle, meta_title, meta_description, is_active, shopify_product_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
                               ->execute([$p['name'], $p['description'], $p['handle'] ?: null, $p['meta_title'] ?: null, $p['meta_description'] ?: null, $p['active'] ? 1 : 0, ($p['shopify_product_id'] ?? 0) ?: null]);
                            $productId = (int) $db->lastInsertId();
                            $r['products']++;
                        }
                    }

                    $sku = $v['sku'];
                    if ($sku === '') {
                        $sku = 'SHOP-' . $vid;
                        $r['placeholder']++;
                    } elseif ($shared) {
                        $sku = mb_substr($sku, 0, 90) . '-' . $vid;
                        $r['shared']++;
                    }

                    $db->prepare('INSERT INTO product_variants (product_id, sku, shopify_variant_id, shopify_item_id, size, colour, price, gst_percent, stock) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)')
                       ->execute([$productId, mb_substr($sku, 0, 100), $vid ?: null, $iid ?: null, $v['size'], $v['colour'], $v['price'], $v['stock']]);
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
                            meta_description = IF(meta_description IS NULL OR meta_description = '', ?, meta_description),
                            shopify_product_id = COALESCE(shopify_product_id, ?)
                         WHERE id = ?"
                    )->execute([$p['handle'] ?: null, $p['meta_title'] ?: null, $p['meta_description'] ?: null, ($p['shopify_product_id'] ?? 0) ?: null, $productId]);
                }

                // follow Shopify's picture, unless the main picture was uploaded in the PIM
                if ($productId && !empty($p['image_url'])) {
                    $db->prepare("UPDATE products SET image_url = ? WHERE id = ? AND (image_url IS NULL OR image_url NOT LIKE '/pim/image%')")->execute([$p['image_url'], $productId]);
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
            '%d new variant(s) in %d new product(s), %d stock count(s) updated, %d already here.',
            $r['created'], $r['products'], $r['updated'], $r['unchanged']
        );

        if ($r['placeholder']) {
            $r['message'] .= ' ' . $r['placeholder'] . ' variant(s) have no SKU in Shopify and got a SHOP-... code (add real SKUs in Shopify when you can).';
        }

        if ($r['shared']) {
            $r['message'] .= ' ' . $r['shared'] . ' variant(s) share a SKU with another variant and got "-<id>" added to theirs.';
        }

        if ($r['skipped']) {
            $r['message'] .= ' ' . $r['skipped'] . ' skipped (no SKU and no Shopify ID).';
        }

        if ($r['truncated']) {
            $r['message'] .= ' ' . $r['truncated'] . ' product(s) have more than 50 variants; only the first 50 were read.';
        }

        return $r;
    }
}
