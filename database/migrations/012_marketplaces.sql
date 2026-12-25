-- OrderPilot 012: Flipkart and Amazon connections, listing status per company, and product images for the PIM.
-- Optional: the PIM does this by itself the first time you open it. Safe to run twice.
ALTER TABLE integrations MODIFY provider ENUM('delhivery','shopify','woocommerce','delhivery_one','r2','flipkart','amazon') NOT NULL;

ALTER TABLE products ADD COLUMN IF NOT EXISTS image_url VARCHAR(600) NULL AFTER handle;

CREATE TABLE IF NOT EXISTS channel_listings (
    variant_id  INT UNSIGNED NOT NULL,
    channel     ENUM('flipkart','amazon') NOT NULL,
    company     VARCHAR(20) NOT NULL,
    status      ENUM('listed','inactive','not_listed','error') NOT NULL,
    external_id VARCHAR(80) NULL,
    price       DECIMAL(10,2) NULL,
    note        VARCHAR(255) NULL,
    checked_at  DATETIME NOT NULL,
    PRIMARY KEY (variant_id, channel, company),
    INDEX idx_cl_view (channel, company, status),
    FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
