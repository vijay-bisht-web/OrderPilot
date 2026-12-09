-- Run once in phpMyAdmin (orderpilot database > SQL tab) on an existing database.

ALTER TABLE product_variants
    ADD COLUMN gst_percent DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER price;

ALTER TABLE orders
    ADD COLUMN gst_amount    DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER discount,
    ADD COLUMN dispatched_at DATETIME NULL AFTER total,
    ADD COLUMN delivered_at  DATETIME NULL AFTER dispatched_at,
    ADD COLUMN rto_at        DATETIME NULL AFTER delivered_at;
