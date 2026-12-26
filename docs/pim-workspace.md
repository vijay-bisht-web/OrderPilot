# OrderPilot PIM — workspace preview

## Shopify, Flipkart and Amazon (update)

- **Sync from Shopify** (PIM dashboard and catalogue) copies products and pictures from the one Shopify store. Text and prices already in OrderPilot are not overwritten.
- **Connections** are added under OrderPilot > Settings: one Flipkart and one Amazon connection for each company (Aakirti, Aggarwal, Shiv Printing).
- **Check listings** on the Flipkart / Amazon pages reads listing status by SKU, up to 100 SKUs per press, oldest checks first. Nothing is changed on the marketplace.
- **Add product** and the product page upload pictures (Cloudflare R2 if connected, otherwise `storage/uploads` on this computer; the database backup does not include that folder).
- **Make catalogue** builds a printable page for one company in any saved colour theme.
- Database changes are applied automatically (same as `database/migrations/012_marketplaces.sql`).

The notes below describe the first preview; where they differ, this section is current.

Select **PIM** beside the theme toggle at the top of any authenticated application page. The new routes start at /pim. Select **OrderPilot** to return to the existing dashboard. Both workspaces use the same session and existing theme preference.

This is a read-only native PHP PIM workspace, not an installation of Pimcore or DataHub.

## What works

- Dashboard backed by the existing products/variants tables, with completeness checks.
- Searchable, paginated catalogue and variant lists; shared product detail and CSV export.
- Size/colour attribute summaries and product-focused data checks.
- Shopify product ID coverage, configured Shopify connections, product-publishing queue status and filtered product activity.
- Dedicated DAM preview and PIM settings.

The workspace uses the existing schema (including migration 008 for product-publishing queue). No new migration is needed. No PIM request performs external calls; the existing background worker and OrderPilot integration behavior remain unchanged. Opening PIM does not start the browser's order-sync poller.

## Try it locally

1. Pull the latest main branch and run OrderPilot as usual.
2. Sign in and choose PIM. Confirm the dashboard values match your existing catalogue.
3. Search for a known SKU, open a product and view its variants; try a data-check filter and export CSV.
4. Open settings and activity logs; verify that shipment/order widgets are absent.
5. Toggle light/dark theme, then switch back to OrderPilot and confirm the theme and login remain.
6. On a narrow screen verify the workspace switch and menu stay usable.

## Next phase

Cloudflare R2 is not connected. The proposed bucket is orderpilot-pim-assets. Implement a server-side storage adapter, private asset access, validated uploads, metadata/relationships and scoped credentials before enabling DAM actions. Never commit access keys. Real Pimcore/DataHub integration, custom attributes, brands and categories require additional setup and design.
