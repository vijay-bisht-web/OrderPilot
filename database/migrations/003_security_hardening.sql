-- Security hardening: a shared rate limiter and optional two-step login (authenticator app).
-- Run once in phpMyAdmin (orderpilot -> Import tab -> choose this file).

CREATE TABLE IF NOT EXISTS rate_limits (
    bucket       CHAR(64) NOT NULL PRIMARY KEY,
    hits         INT UNSIGNED NOT NULL DEFAULT 0,
    window_start DATETIME NOT NULL,
    INDEX idx_rate_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE admins
    ADD COLUMN totp_secret_enc    TEXT NULL AFTER password_hash,
    ADD COLUMN totp_enabled       TINYINT(1) NOT NULL DEFAULT 0 AFTER totp_secret_enc,
    ADD COLUMN totp_last_step     BIGINT NULL AFTER totp_enabled,
    ADD COLUMN recovery_codes     TEXT NULL AFTER totp_last_step,
    ADD COLUMN password_changed_at DATETIME NULL AFTER recovery_codes;
