-- Inventory ledger, stock indexes and product SEO fields.
-- Run once (phpMyAdmin > orderpilot > Import). "Duplicate column" means it was already applied.

ALTER TABLE products
    ADD COLUMN handle           VARCHAR(200) NULL AFTER description,
    ADD COLUMN meta_title       VARCHAR(255) NULL AFTER handle,
    ADD COLUMN meta_description VARCHAR(500) NULL AFTER meta_title;

ALTER TABLE product_variants
    ADD INDEX idx_variants_stock (stock);

-- Every change of stock, with who/why: powers the History popup and Undo
CREATE TABLE stock_movements (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    variant_id  INT UNSIGNED NOT NULL,
    change_qty  INT NOT NULL,
    stock_after INT NOT NULL,
    reason      VARCHAR(20) NOT NULL,
    note        VARCHAR(255) NULL,
    batch       CHAR(16) NULL,
    undone      TINYINT(1) NOT NULL DEFAULT 0,
    order_id    INT UNSIGNED NULL,
    admin_id    INT UNSIGNED NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_movements_variant (variant_id, id),
    INDEX idx_movements_batch (batch),
    FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
