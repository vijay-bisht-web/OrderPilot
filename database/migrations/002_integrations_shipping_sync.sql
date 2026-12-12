-- Run once in phpMyAdmin (orderpilot database > SQL tab) on an existing database.
-- Adds: integrations, logs, shipment tracking, NDR, RTO, COD remittance, returns, refunds, login throttling.

CREATE TABLE integrations (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    provider         ENUM('delhivery','shopify','woocommerce') NOT NULL,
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

ALTER TABLE product_variants
    ADD COLUMN weight_grams INT UNSIGNED NULL AFTER stock;

ALTER TABLE orders
    ADD COLUMN integration_id       INT UNSIGNED NULL AFTER source,
    ADD COLUMN external_ref         VARCHAR(100) NULL AFTER external_order_id,
    ADD COLUMN prices_include_gst   BOOLEAN NOT NULL DEFAULT TRUE AFTER gst_amount,
    ADD COLUMN fulfilment_synced_at DATETIME NULL,
    ADD COLUMN notes                VARCHAR(500) NULL;

ALTER TABLE shipments
    ADD COLUMN integration_id      INT UNSIGNED NULL AFTER order_id,
    ADD COLUMN weight_grams        INT UNSIGNED NOT NULL DEFAULT 500,
    ADD COLUMN status_type         VARCHAR(10) NULL,
    ADD COLUMN status_code         VARCHAR(20) NULL,
    ADD COLUMN last_location       VARCHAR(150) NULL,
    ADD COLUMN last_scan_at        DATETIME NULL,
    ADD COLUMN last_instructions   VARCHAR(255) NULL,
    ADD COLUMN pickup_requested_at DATETIME NULL,
    ADD COLUMN cancelled_at        DATETIME NULL,
    ADD COLUMN rto_status          ENUM('none','initiated','in_transit','received') NOT NULL DEFAULT 'none',
    ADD COLUMN rto_received_at     DATETIME NULL,
    ADD COLUMN last_tracked_at     DATETIME NULL;
