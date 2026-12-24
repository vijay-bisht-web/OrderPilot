-- OrderPilot 011: allow a Cloudflare R2 (file storage) connection for the PIM.
-- Optional: the app does this by itself the first time you save an R2 connection. Safe to run twice.
ALTER TABLE integrations MODIFY provider ENUM('delhivery','shopify','woocommerce','delhivery_one','r2') NOT NULL;
