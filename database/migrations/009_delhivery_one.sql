-- OrderPilot 009: allow a "Delhivery One" connection (the newer Delhivery account API) next to the existing Delhivery token.
-- Run once in phpMyAdmin: click the orderpilot database first, then Import. Safe to run twice.
ALTER TABLE integrations MODIFY provider ENUM('delhivery','shopify','woocommerce','delhivery_one') NOT NULL;
