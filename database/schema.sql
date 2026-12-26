CREATE TABLE admins (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(100) NOT NULL,
    email         VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    totp_secret_enc TEXT NULL,
    totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
    totp_last_step BIGINT NULL,
    recovery_codes TEXT NULL,
    password_changed_at DATETIME NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE customers (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(150) NOT NULL,
    phone      VARCHAR(20)  NOT NULL,
    email      VARCHAR(150) NULL,
    address    VARCHAR(255) NULL,
    city       VARCHAR(100) NULL,
    state      VARCHAR(100) NULL,
    pincode    VARCHAR(10)  NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_customers_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE products (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(200) NOT NULL,
    description TEXT NULL,
    handle      VARCHAR(200) NULL,
    image_url   VARCHAR(600) NULL,
    shopify_product_id BIGINT UNSIGNED NULL,
    meta_title  VARCHAR(255) NULL,
    meta_description VARCHAR(500) NULL,
    is_active   BOOLEAN NOT NULL DEFAULT TRUE,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_products_shopify (shopify_product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_variants (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id INT UNSIGNED NOT NULL,
    sku        VARCHAR(100) NOT NULL UNIQUE,
    shopify_variant_id BIGINT UNSIGNED NULL,
    shopify_item_id    BIGINT UNSIGNED NULL,
    size       VARCHAR(50) NULL,
    colour     VARCHAR(50) NULL,
    price      DECIMAL(10,2) NOT NULL,
    gst_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
    stock      INT NOT NULL DEFAULT 0,
    weight_grams INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_variants_stock (stock),
    INDEX idx_variants_shopify (shopify_variant_id),
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE orders (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_number      VARCHAR(50) NOT NULL UNIQUE,
    customer_id       INT UNSIGNED NOT NULL,
    source            ENUM('manual','shopify','woocommerce') NOT NULL DEFAULT 'manual',
    integration_id    INT UNSIGNED NULL,
    external_order_id VARCHAR(100) NULL,
    external_ref      VARCHAR(100) NULL,
    status            ENUM('pending','confirmed','packed','shipped','delivered','cancelled','returned') NOT NULL DEFAULT 'pending',
    shipping_name     VARCHAR(150) NOT NULL,
    shipping_phone    VARCHAR(20)  NOT NULL,
    shipping_address  VARCHAR(255) NOT NULL,
    shipping_city     VARCHAR(100) NOT NULL,
    shipping_state    VARCHAR(100) NOT NULL,
    shipping_pincode  VARCHAR(10)  NOT NULL,
    subtotal          DECIMAL(10,2) NOT NULL DEFAULT 0,
    shipping_charge   DECIMAL(10,2) NOT NULL DEFAULT 0,
    discount          DECIMAL(10,2) NOT NULL DEFAULT 0,
    gst_amount        DECIMAL(10,2) NOT NULL DEFAULT 0,
    prices_include_gst BOOLEAN NOT NULL DEFAULT TRUE,
    total             DECIMAL(10,2) NOT NULL DEFAULT 0,
    dispatched_at     DATETIME NULL,
    delivered_at      DATETIME NULL,
    rto_at            DATETIME NULL,
    fulfilment_synced_at DATETIME NULL,
    notes             VARCHAR(500) NULL,
    created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_source_order (source, external_order_id),
    INDEX idx_orders_status (status),
    INDEX idx_orders_created (created_at),
    FOREIGN KEY (customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_items (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id     INT UNSIGNED NOT NULL,
    variant_id   INT UNSIGNED NULL,
    product_name VARCHAR(200) NOT NULL,
    sku          VARCHAR(100) NULL,
    quantity     INT UNSIGNED NOT NULL,
    unit_price   DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE payments (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id       INT UNSIGNED NOT NULL,
    method         ENUM('cod','prepaid') NOT NULL,
    status         ENUM('pending','paid','failed','refunded') NOT NULL DEFAULT 'pending',
    amount         DECIMAL(10,2) NOT NULL,
    transaction_id VARCHAR(150) NULL,
    paid_at        DATETIME NULL,
    remitted_at    DATETIME NULL,
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE shipments (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id     INT UNSIGNED NOT NULL,
    integration_id INT UNSIGNED NULL,
    courier      VARCHAR(50) NOT NULL DEFAULT 'delhivery',
    awb_number   VARCHAR(100) NULL UNIQUE,
    status       VARCHAR(100) NOT NULL DEFAULT 'created',
    shipped_at   DATETIME NULL,
    delivered_at DATETIME NULL,
    weight_grams INT UNSIGNED NOT NULL DEFAULT 500,
    status_type  VARCHAR(10) NULL,
    status_code  VARCHAR(20) NULL,
    last_location VARCHAR(150) NULL,
    last_scan_at DATETIME NULL,
    last_instructions VARCHAR(255) NULL,
    pickup_requested_at DATETIME NULL,
    cancelled_at DATETIME NULL,
    rto_status   ENUM('none','initiated','in_transit','received') NOT NULL DEFAULT 'none',
    rto_received_at DATETIME NULL,
    last_tracked_at DATETIME NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_status_history (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id   INT UNSIGNED NOT NULL,
    old_status VARCHAR(30) NULL,
    new_status VARCHAR(30) NOT NULL,
    changed_by INT UNSIGNED NULL,
    note       VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (changed_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE integrations (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    provider         ENUM('delhivery','shopify','woocommerce','delhivery_one','r2','flipkart','amazon') NOT NULL,
    label            VARCHAR(100) NOT NULL,
    config_encrypted TEXT NOT NULL,
    is_active        BOOLEAN NOT NULL DEFAULT TRUE,
    last_synced_at   DATETIME NULL,
    last_status      VARCHAR(255) NULL,
    created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE api_logs (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    integration_id   INT UNSIGNED NULL,
    provider         VARCHAR(20) NOT NULL,
    method           VARCHAR(10) NOT NULL,
    url              VARCHAR(500) NOT NULL,
    http_status      INT NULL,
    duration_ms      INT UNSIGNED NOT NULL DEFAULT 0,
    request_excerpt  TEXT NULL,
    response_excerpt TEXT NULL,
    error            VARCHAR(255) NULL,
    created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_api_logs_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE activity_logs (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admin_id   INT UNSIGNED NULL,
    action     VARCHAR(60) NOT NULL,
    entity     VARCHAR(40) NULL,
    entity_id  INT UNSIGNED NULL,
    details    VARCHAR(500) NULL,
    ip         VARCHAR(45) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_activity_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sync_runs (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    integration_id INT UNSIGNED NOT NULL,
    started_at     DATETIME NOT NULL,
    finished_at    DATETIME NULL,
    fetched        INT UNSIGNED NOT NULL DEFAULT 0,
    created        INT UNSIGNED NOT NULL DEFAULT 0,
    skipped        INT UNSIGNED NOT NULL DEFAULT 0,
    failed         INT UNSIGNED NOT NULL DEFAULT 0,
    message        VARCHAR(500) NULL,
    INDEX idx_sync_runs_integration (integration_id, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE shipment_scans (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    shipment_id  INT UNSIGNED NOT NULL,
    scanned_at   DATETIME NOT NULL,
    status       VARCHAR(100) NOT NULL,
    status_code  VARCHAR(20) NULL,
    location     VARCHAR(150) NOT NULL DEFAULT '',
    instructions VARCHAR(255) NULL,
    UNIQUE KEY uq_scan (shipment_id, scanned_at, status, location),
    FOREIGN KEY (shipment_id) REFERENCES shipments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ndr_cases (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    shipment_id INT UNSIGNED NOT NULL UNIQUE,
    order_id    INT UNSIGNED NOT NULL,
    status_code VARCHAR(20) NULL,
    reason      VARCHAR(255) NULL,
    attempts    INT UNSIGNED NOT NULL DEFAULT 1,
    status      ENUM('open','action_requested','resolved','rto') NOT NULL DEFAULT 'open',
    action      VARCHAR(30) NULL,
    action_note VARCHAR(255) NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (shipment_id) REFERENCES shipments(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cod_remittances (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    awb_number      VARCHAR(100) NOT NULL UNIQUE,
    order_id        INT UNSIGNED NULL,
    amount          DECIMAL(10,2) NOT NULL,
    expected_amount DECIMAL(10,2) NULL,
    utr             VARCHAR(100) NULL,
    remittance_number VARCHAR(60) NULL,
    remitted_on     DATE NULL,
    match_status    ENUM('matched','amount_mismatch','unknown_awb','accepted') NOT NULL,
    imported_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE returns (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id   INT UNSIGNED NOT NULL,
    status     ENUM('requested','approved','received','rejected') NOT NULL DEFAULT 'requested',
    reason     VARCHAR(255) NULL,
    restocked  BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE refunds (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id    INT UNSIGNED NOT NULL,
    return_id   INT UNSIGNED NULL,
    amount      DECIMAL(10,2) NOT NULL,
    method      VARCHAR(50) NULL,
    reference   VARCHAR(100) NULL,
    reason      VARCHAR(255) NULL,
    refunded_at DATETIME NOT NULL,
    created_by  INT UNSIGNED NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (return_id) REFERENCES returns(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip           VARCHAR(45) NOT NULL,
    email        VARCHAR(150) NOT NULL,
    attempted_at DATETIME NOT NULL,
    INDEX idx_login_ip (ip, attempted_at),
    INDEX idx_login_email (email, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE webhook_events (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source      VARCHAR(20) NOT NULL,
    event_id    VARCHAR(100) NOT NULL,
    received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_webhook (source, event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rate_limits (
    bucket       CHAR(64) NOT NULL PRIMARY KEY,
    hits         INT UNSIGNED NOT NULL DEFAULT 0,
    window_start DATETIME NOT NULL,
    INDEX idx_rate_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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


CREATE TABLE IF NOT EXISTS shield_jail (
    ip               VARCHAR(45)  NOT NULL PRIMARY KEY,
    reason           VARCHAR(160) NOT NULL,
    blocked_until    DATETIME     NOT NULL,
    times_blocked    INT UNSIGNED NOT NULL DEFAULT 1,
    requests_since   BIGINT UNSIGNED NOT NULL DEFAULT 0,
    first_blocked_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_jail_until (blocked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shield_events (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip         VARCHAR(45)  NOT NULL,
    kind       VARCHAR(30)  NOT NULL,
    detail     VARCHAR(255) NULL,
    user_agent VARCHAR(200) NULL,
    blocked    TINYINT(1)   NOT NULL DEFAULT 0,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_shield_ip (ip),
    INDEX idx_shield_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS product_push (
    product_id INT UNSIGNED NOT NULL PRIMARY KEY,
    fields     VARCHAR(80)  NOT NULL,
    queued_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    pushed_at  DATETIME     NULL,
    attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_error VARCHAR(255) NULL,
    INDEX idx_pp_pending (pushed_at, attempts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS product_images (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id INT UNSIGNED NOT NULL,
    storage    ENUM('local','r2') NOT NULL,
    file_key   VARCHAR(200) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pi_product (product_id, id),
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
