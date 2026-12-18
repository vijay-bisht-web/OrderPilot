-- OrderPilot 006: queue of stock changes waiting to be sent to Shopify.
-- Safe to run more than once.
CREATE TABLE IF NOT EXISTS stock_push (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    variant_id INT UNSIGNED NOT NULL,
    delta      INT          NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    pushed_at  DATETIME     NULL,
    attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_error VARCHAR(255) NULL,
    INDEX idx_push_pending (pushed_at, attempts),
    INDEX idx_push_variant (variant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
