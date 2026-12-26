<?php

/**
 * Product images uploaded in the PIM. They go to Cloudflare R2 when it is connected, otherwise to storage/uploads
 * on this computer. Either way the browser reads them through /pim/image, so only a logged-in admin sees them.
 * products.image_url holds the main picture (the one chosen here, or else Shopify's).
 */
final class PimImages
{
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const MAX_PER_PRODUCT = 12;
    private const TYPES = [IMAGETYPE_JPEG => ['jpg', 'image/jpeg'], IMAGETYPE_PNG => ['png', 'image/png'], IMAGETYPE_WEBP => ['webp', 'image/webp']];

    public static function folder(): string
    {
        return ROOT_PATH . '/storage/uploads';
    }

    public static function forProduct(PDO $db, int $productId): array
    {
        $statement = $db->prepare('SELECT id, storage, file_key FROM product_images WHERE product_id = ? ORDER BY id');
        $statement->execute([$productId]);

        return $statement->fetchAll();
    }

    /** Checks the file really is a picture, saves it and returns the new image id. */
    public static function add(PDO $db, int $productId, string $path): int
    {
        $size = is_file($path) ? filesize($path) : 0;
        $info = $size ? @getimagesize($path) : false;

        if (!$info || !isset(self::TYPES[$info[2]]) || $size > self::MAX_BYTES || $info[0] > 8000 || $info[1] > 8000) {
            throw new RuntimeException('Use a JPG, PNG or WEBP picture up to 8 MB.');
        }

        if (count(self::forProduct($db, $productId)) >= self::MAX_PER_PRODUCT) {
            throw new RuntimeException('A product can have up to ' . self::MAX_PER_PRODUCT . ' uploaded pictures.');
        }

        [$extension, $mime] = self::TYPES[$info[2]];
        $key = 'products/' . $productId . '/' . bin2hex(random_bytes(12)) . '.' . $extension;
        $r2  = R2Storage::active();

        if ($r2) {
            $r2->put($key, (string) file_get_contents($path), $mime);
        } else {
            $target = self::folder() . '/' . $key;

            if ((!is_dir(dirname($target)) && !mkdir(dirname($target), 0775, true)) || !copy($path, $target)) {
                throw new RuntimeException('Could not save the picture in storage/uploads.');
            }
        }

        $db->prepare('INSERT INTO product_images (product_id, storage, file_key) VALUES (?, ?, ?)')
           ->execute([$productId, $r2 ? 'r2' : 'local', $key]);
        $id = (int) $db->lastInsertId();

        // an uploaded picture becomes the main one unless another upload already is
        $db->prepare("UPDATE products SET image_url = ? WHERE id = ? AND (image_url IS NULL OR image_url NOT LIKE '/pim/image%')")
           ->execute(['/pim/image?id=' . $id, $productId]);

        return $id;
    }

    public static function find(PDO $db, int $id): ?array
    {
        $statement = $db->prepare('SELECT * FROM product_images WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetch() ?: null;
    }

    public static function makeMain(PDO $db, array $image): void
    {
        $db->prepare('UPDATE products SET image_url = ? WHERE id = ?')->execute(['/pim/image?id=' . $image['id'], $image['product_id']]);
    }

    public static function delete(PDO $db, array $image): void
    {
        if ($image['storage'] === 'r2') {
            R2Storage::active()?->delete($image['file_key']);
        } else {
            @unlink(self::folder() . '/' . $image['file_key']);
        }

        $db->prepare('DELETE FROM product_images WHERE id = ?')->execute([$image['id']]);
        $next = self::forProduct($db, (int) $image['product_id']);
        $db->prepare('UPDATE products SET image_url = ? WHERE id = ? AND image_url = ?')
           ->execute([$next ? '/pim/image?id=' . $next[0]['id'] : null, $image['product_id'], '/pim/image?id=' . $image['id']]);
    }
}
