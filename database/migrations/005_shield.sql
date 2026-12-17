-- 005: the Shield (attack barrier). Run once in phpMyAdmin > orderpilot > Import.
-- shield_jail   = addresses that are currently blocked (they only ever see fake errors)
-- shield_events = a short record of what each blocked address tried, shown on the Security page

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
