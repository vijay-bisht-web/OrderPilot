-- OrderPilot 007: remember each variant's Shopify ID, so variants without a SKU can be imported,
-- matched on orders, and have their stock sent to Shopify. Safe to run more than once.
ALTER TABLE product_variants
    ADD COLUMN IF NOT EXISTS shopify_variant_id BIGINT UNSIGNED NULL AFTER sku,
    ADD COLUMN IF NOT EXISTS shopify_item_id    BIGINT UNSIGNED NULL AFTER shopify_variant_id,
    ADD INDEX IF NOT EXISTS idx_variants_shopify (shopify_variant_id);
