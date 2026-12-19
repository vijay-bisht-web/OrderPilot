-- OrderPilot 008: send product title, description and SEO (meta title / meta description) edits to Shopify.
-- Safe to run more than once.
ALTER TABLE products
    ADD COLUMN IF NOT EXISTS shopify_product_id BIGINT UNSIGNED NULL AFTER handle,
    ADD INDEX IF NOT EXISTS idx_products_shopify (shopify_product_id);

CREATE TABLE IF NOT EXISTS product_push (
    product_id INT UNSIGNED NOT NULL PRIMARY KEY,
    fields     VARCHAR(80)  NOT NULL,
    queued_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    pushed_at  DATETIME     NULL,
    attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_error VARCHAR(255) NULL,
    INDEX idx_pp_pending (pushed_at, attempts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
