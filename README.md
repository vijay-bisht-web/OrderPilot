# OrderPilot

Order management for BabyZone: manual orders, products and customers, GST invoices, Delhivery shipping
(AWB, tracking, failed deliveries, returns to origin), Shopify and WooCommerce order sync,
COD remittance, refunds, returns, reports and CSV import/export.

PHP 8.4 · MariaDB 10.11 · Apache · Bootstrap 5 · Chart.js

## Updating an existing install (your PC)

1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. In the VS Code terminal: `cd C:\xampp\htdocs\OrderPilot` then `git pull origin main`.
3. **Run the database updates once each, in order.** Open `http://localhost/phpmyadmin`, click `orderpilot`,
   open the **Import** tab, choose `database\migrations\002_integrations_shipping_sync.sql`, click **Import**.
   Then do the same with `database\migrations\003_security_hardening.sql`, and then
   `database\migrations\004_inventory_and_seo.sql` (inventory history and the product SEO fields), and then
   `database\migrations\005_shield.sql` (the attack barrier).
   (If you used the SQL tab before, paste the *contents* of the file, never its name.)
   Running one twice shows "Duplicate column" or "already exists", which is harmless.
4. **Create the encryption key once:** `C:\xampp\php\php.exe database\generate_key.php`.
   It adds `APP_KEY` to your `.env`. **Back up `.env`:** without this key the saved API keys cannot be read
   and you would have to enter them again.
5. Open `http://orderpilot.test/` and log in.

A brand-new install uses `database/schema.sql` instead of the migrations.

## Where to put the API keys

Never in a file and never in chat. Open **Settings** (`/settings`), choose **+ Add**, fill the form and save.
Keys are stored encrypted in the database. After saving, press **Test connection**.

### Delhivery
| Field | What to enter |
|---|---|
| Environment | **Staging** first. Switch to Production when staging works. |
| API token | From your Delhivery client account (staging and production tokens are different). |
| Client name | Your registered client name at Delhivery. |
| Pickup location | **Exactly** as registered at Delhivery, including capitals and spaces. |
| Seller / return details | Name, address, pincode, phone shown on labels and used for returns. |

Then open an order from the Orders page, press **Create Delhivery shipment**, and check the AWB appears under **Shipments**.

### Shopify
Create an app in the Shopify **Dev Dashboard** for your store, give it read access to orders and write access to
fulfilments, install it, and enter the store domain (`yourstore.myshopify.com`), client ID and client secret.
OrderPilot fetches and renews the 24-hour token by itself.

### WooCommerce
In WooCommerce → Settings → Advanced → REST API, create a key with **Read/Write** access. Enter the site address
(must be `https://`), consumer key and consumer secret. For tracking numbers on the customer's order page install
the *WooCommerce Shipment Tracking* plugin; without it the AWB is added as an order note instead.

## Keeping tracking and orders up to date (Windows Task Scheduler)

`localhost` cannot receive live updates from Delhivery or the stores, so a small background job checks them.
In PowerShell (run once):

```powershell
schtasks /Create /SC MINUTE /MO 30 /TN "OrderPilot track" /TR "C:\xampp\php\php.exe C:\xampp\htdocs\OrderPilot\bin\worker.php track"
schtasks /Create /SC MINUTE /MO 15 /TN "OrderPilot sync"  /TR "C:\xampp\php\php.exe C:\xampp\htdocs\OrderPilot\bin\worker.php sync"
```

**You do not need Task Scheduler.** While OrderPilot is open in a browser it checks every 5 minutes whether a sync is due and runs it by itself (stores, Delhivery One, tracking, stock and product pushes). The **Sync now** button on the Orders page forces one. Only one sync runs at a time, so several tabs or users are safe. This works on any hosting. The worker below is only for syncing while nobody has OrderPilot open.

`php bin\worker.php all` runs both once by hand. On Linux use cron with the same commands.
The Shipments page also has a **Refresh tracking** button.

## Running the automated tests

1. In phpMyAdmin create an empty database named `orderpilot_test`.
2. PowerShell: `$env:DB_NAME="orderpilot_test"; C:\xampp\php\php.exe tests\run.php`

It empties the database it runs on, so it refuses any name that does not end in `_test`.
Expect `0 failed` at the end.

## Inventory and product SEO

**Inventory** (Sales > Inventory) lists every variant with its stock.
- Filter tiles: **All / In stock / Low stock / Out of stock**. Low stock means 4 units or fewer (1 to 4); change it in `config/inventory.php`.
- Press **+ / -** (hold Shift for 10) or type a number on as many rows as you like, then press **Save changes** once.
  If someone changed a row while you were editing, that row is skipped and you are told.
- **Bulk update:** tick rows (or "select all matching" to cover every page of a filter), then **Add**, **Remove** or **Set to** a quantity.
  Stock never goes below zero.
- Every change is written to a history (the clock button on each row). **Undo** reverses the last save, bulk update or import for 30 minutes.
- **CSV:** *Export CSV* respects the current filter; *Import CSV* takes `sku, quantity, mode` (set, add or remove). A file is imported all or nothing.
- Orders, returns and synced store orders write to the same history, so it always adds up.

**Products** (Sales > Products): click a product name to open it.
- Edit name, description, web address, **meta title** and **meta description**. A live counter, a colour bar and a flag sit under each field,
  with a preview of how the result looks on Google, an SEO checklist and a score.
- The limits count **characters, not words**. Google shows about 60 characters of a title and 160 of a description.
  Shopify refuses more than 70 and 320. So: up to 60 / 160 is green, 61-70 / 161-320 is amber ("may be cut off"),
  and over 70 / 320 is red and cannot be saved.
- **Suggest from product** drafts the text. **Draft all missing SEO** (top of the page) fills only empty fields and never changes existing text.
- **SEO CSV** (export, template, import) edits `product_name, handle, meta_title, meta_description, description` in bulk.

These meta fields are stored in OrderPilot. They are not yet pushed to Shopify.

## Look and feel

- **Dark / light theme:** the moon or sun button in the top bar. Your choice is remembered in this browser. Invoices and PDFs always stay black on white.
- **Sidebar:** click a section name (Sales, Shipping...) to open or close it; the section of the page you are on opens by itself.
  The panel button in the top bar shrinks the sidebar to icons only (hover an icon to see its name). Both choices are remembered.
- **Motion layer** (`public/assets/css/motion.css`, `public/assets/js/motion.js`): headings fade in word by word with one italic serif accent word,
  buttons have a light sweep on hover and a ripple where you press, cards glow and tilt slightly under the mouse, cards further down the page
  fade in as you scroll, a soft aurora drifts in the background, and pages cross-fade while the sidebar and top bar stay still.
  It is decoration only: it switches itself off when your device asks for reduced motion, and the mouse-only effects are skipped on touch screens.
  To remove it completely, delete the two `motion` lines in `app/Views/layouts/main.php` (and the login pages).

**Theme button.** Switching dark/light grows the new theme out of the theme button like a bubble across the whole page, with small bubbles popping along the way (about 1.1 seconds). It uses the browser's View Transitions; browsers without them, or devices set to "reduce motion", just fade over. The code is `sweepTheme()` in `public/assets/js/ui.js` and the `.tfx` rules in `motion.css`; change `DURATION` to make it faster or slower.

## Security

What is built in, in plain words:

| Area | What the app does |
|---|---|
| Login | Passwords stored as one-way hashes. Wrong-password limit per address and email (a stranger cannot lock you out from their own address). Same response time for unknown emails. Every login, failed login and logout is logged. |
| Two-step login | Optional code from an authenticator app (Account page), with 8 one-time backup codes. A code cannot be used twice. |
| Sessions | HttpOnly and SameSite cookies, `Secure` on https, new session id at login, logout after 2 hours idle or 12 hours total, other sessions end when the password or two-step setting changes, private pages are never cached. |
| Forms | Every form carries a secret token, checked in one place for all pages. Order forms also carry a one-time token so a double click or refresh cannot create the order twice. |
| Browser rules | Strict Content-Security-Policy (only our own scripts run; libraries and fonts are served from `public/assets/vendor`, nothing is loaded from outside), no framing, no sniffing, HSTS on https. |
| Database | Prepared statements everywhere. API keys are encrypted with `APP_KEY`. |
| Uploads | CSV only: extension, size, real text content, row and cell limits, spreadsheet-formula neutralised on export. |
| Outside calls | On a live server the app refuses to call private or internal addresses (protects against a poisoned store address in Settings). |
| Webhooks | Signature checked, repeated events ignored, size and rate limited. |
| Rate limits | Login, two-step codes, password change, pincode lookup and webhooks. |
| Logs | Activity log for logins, creations, imports, exports, settings changes, shipments, refunds. Secrets are removed from API logs. |
| Errors | Friendly 403/404/429/500 pages. Details are hidden unless `APP_ENV=local`. |
| Monitoring and backups | `/health` for uptime monitors. `bin/backup.php` makes compressed database backups. |

Settings you can add to `.env` (all optional):

| Setting | Meaning |
|---|---|
| `APP_ENV=production` | Set this on the live server. Hides errors and forces https. |
| `FORCE_HTTPS=false` | Only if https is handled elsewhere. |
| `TRUST_PROXY=true` | Only when the site is behind your own proxy or Cloudflare, which sets the real address and protocol headers. Never set it when the server can also be reached directly. |
| `PROXY_HOPS=2` | How many proxies of yours sit in front (default 1). |
| `TURNSTILE_SITE_KEY` and `TURNSTILE_SECRET_KEY` | Free Cloudflare "I am not a robot" check on the login form. Needs both. |

Turn on two-step login: log in, click your name at the bottom of the sidebar, then **Set up**.

Backups: `C:\xampp\php\php.exe bin\backup.php` saves into `storage\backups` (newest 14 kept). Schedule it nightly in
Windows Task Scheduler like the worker. Backups do **not** contain `.env`; keep a separate copy of `.env`.

Does not apply to this app (single admin, one database, no public API): row-level security, per-user record access (IDOR),
a public database key, cross-origin (CORS) access, private storage buckets.

Update the bundled libraries from time to time: see `public/assets/vendor/VERSIONS.md`.

### The Shield (attack barrier) and the Security page

Every request is checked before any page runs (`app/Core/Shield.php`). A visitor is **blocked** when they
- ask for a trap address no real visitor uses (`/wp-login.php`, `/.env`, `/phpmyadmin`, `/.git`, `/backup.sql` ...): blocked at once,
- use a known hacking tool (sqlmap, nikto, nmap, wpscan, gobuster ...): blocked at once,
- try to climb out of the folder (`../`, `%2e%2e`, null bytes, double-encoded): blocked at once,
- put attack text in the address (`UNION SELECT`, `<script>`, `sleep(`, `php://`, `${jndi:` ...): blocked on the second try,
- keep asking for pages that do not exist (more than 12 in 5 minutes), or send 5 forged Shopify/WooCommerce webhooks.

A blocked address gets **only fake errors** (`app/Core/Decoy.php`): invented PHP crashes, database errors, gateway timeouts, Java and
Python traces, a different one every time, for every address and method. It never reaches the login page, Settings or any key, and nothing
in the fake errors is real. Blocks last 24 hours, doubling for each repeat (up to 7 days); a forged-webhook block lasts 30 minutes.

Never blocked: you while you are logged in, this PC itself (unless `SHIELD_LOCAL=on` in `.env`, for testing), and addresses in `SHIELD_ALLOW_IPS`.
If the database is down or the update was not run, the Shield switches itself off and the site works as before.

**Security page** (System > Security): who is blocked and why, what was tried, **Unblock**, and **Block an address**.
If you ever block yourself: `C:\xampp\php\php.exe bin\shield.php unblock YOUR.IP` (or `unblock all`, or `list`).

Optional `.env` settings:
- `ADMIN_ALLOW_IPS=203.0.113.7` makes the whole app invisible to everyone except these addresses (comma separated). Store webhooks and `/health` stay open.
  Use it only with an address that does not change, or you lock yourself out (the command above fixes that).
- `SHIELD_ALLOW_IPS=...` addresses that are never blocked.
- `SHIELD_DELAY_MS=180` the small pause before a fake error (60-1500).
- Behind a proxy or Cloudflare, also set `TRUST_PROXY=true`, otherwise every visitor looks like the proxy's address.

**Integration lock.** Adding, changing or removing a Shopify, Delhivery or WooCommerce connection asks for your password again
(valid for 10 minutes). Five wrong passwords end the session. A stolen login session alone cannot change the keys.

## Going live (later)

- Use a real server with **HTTPS**, and set `APP_ENV=production` in `.env` (hides error details, uses secure cookies).
  Behind a TLS-terminating proxy also set `TRUST_PROXY=true`, or the site will redirect to https forever.
- Create a dedicated database user with a strong password instead of `root` with no password.
- Point the web root at `public/` only. Keep `.env` and `storage/` outside what the web can reach.
- Back up the database **and** `.env` (it holds `APP_KEY`).
- With a public HTTPS address, Shopify and WooCommerce webhooks (`/webhooks/shopify`, `/webhooks/woocommerce`)
  give instant updates; the scheduled job keeps working as a safety net.

## Folder guide

| Folder | Purpose |
|---|---|
| `app/Controllers` | One class per area (orders, shipments, settings…) |
| `app/Services` | The business rules: orders, shipments, Delhivery, Shopify, WooCommerce, imports, sync |
| `app/Core` | Router, helpers, encryption, HTTP client |
| `app/Views` | HTML pages |
| `database` | `schema.sql`, `migrations/`, key generator |
| `bin/worker.php` | Background tracking and sync job |
| `bin/backup.php` | Database backup |
| `tests/run.php` | Automated checks |
| `storage/logs` | Error log (ignored by Git) |

## Colour palette

OrderPilot uses **Teal Ocean** (`#062C30`, `#0B6B6E`, `#0FA3A8`, `#2ED4C7`, `#82ECE4`, `#D9FAF6`) for the light theme and **Arctic Ice** (`#0B2A3D`, `#104E6F`, `#1E7EA0`, `#4DB6D6`, `#A9E4F7`, `#E6F8FF`) for the dark theme. The colours are defined once as tokens at the top of `public/assets/css/app.css` (light) and in the dark-theme block further down, so a new palette only needs those values, `motion.css` (glow and aurora) and the chart colours in `app/Views/dashboard.php` changed.

## Sign-in page

- `public/assets/js/auth.js` sends the login (and two-step code) form with `fetch`, so a wrong password shows a sliding popup instead of reloading the page, and what was typed stays in the boxes. The server answers JSON only when the request carries `X-Requested-With: fetch` and `Accept: application/json` (see `wantsJson()` in `app/Core/helpers.php` and `AuthController`). Without JavaScript the form still posts normally and shows the error as text.
- `public/assets/js/dotfield.js` draws the login background (WebGL): a grid of tiny dots that rise in a dome and glow white around the mouse or finger, then settle. It draws only while something moves and stays still when the device asks for reduced motion. `SPACING`, `RADIUS`, `LIFT`, `RISE` and `FALL` are at the top of the file.
- `public/assets/js/pixelglow.js` draws the two-step verification background: plain black with a faint grid. The square under the mouse or finger glows, each new square in the next colour of the saved palettes, and fades out behind it. `SIZE` (square size), `FADE` (trail length) and `COLOURS` are at the top of the file.
- `public/assets/css/auth.css` holds the floating glass card, the popup and the phone layout.

## Orders shipped by Delhivery's own Shopify app

If Shopify already sends your orders to Delhivery (New, then Ready to ship), OrderPilot does not need to create those shipments. When the Shopify sync sees a fulfilment whose tracking company or link is Delhivery, `ShipmentService::adopt()` records that AWB: the order becomes **packed** (ready to ship), appears on **Shipments**, and the normal tracking refresh moves it to shipped, delivered, failed delivery or RTO. The AWB is never sent back to Shopify. Orders with no AWB yet stay **pending** (Delhivery's "New"). Needs the Shopify connection (Settings) and the Delhivery token (for tracking).

## Copying your Shopify products into Inventory

Inventory has an **Import from Shopify** button (visible when Shopify is connected). It reads your products and copies each variant's SKU, size, colour, price, stock, handle and SEO title/description (`ProductImporter`). Rules: a SKU already in OrderPilot is never duplicated and keeps its price and GST %; new SKUs start at GST 0 % (set it afterwards); stock is copied for new SKUs, and for existing SKUs only if **Update stock** is ticked; SEO text only fills blanks; archived products and variants without a SKU are skipped. Every stock change is written to the stock history. The Shopify app needs the `read_products` and `read_inventory` scopes.

## Stock added in OrderPilot also changes Shopify

When Shopify is connected, stock you add or remove in OrderPilot is sent to Shopify as a **change** (for example +20), not as a total, so sales made in Shopify in the meantime are never overwritten.

* **Sent:** edits on the Inventory page (+/-), bulk add/remove/set, CSV inventory import, Undo, and stock used by orders you create in OrderPilot (also returned to Shopify on cancel/return).
* **Not sent:** stock from Shopify orders (Shopify already took it), and the "Import from Shopify" copy.
* **If Shopify says no** (token, scope, SKU not found), the change waits in a queue. The Inventory page shows "N variants not yet updated in Shopify" with a **Retry now** button, and the background worker retries too.
* **Needed on the Shopify app:** scopes `read_inventory`, `write_inventory` and `read_locations`. Release a new version and update the app on the store.
* **Settings > Shopify:** "Send stock changes to Shopify" (Yes/No) and, only if you have several locations, "Stock location ID".
* **Match is by SKU.** A SKU missing in Shopify, or used twice there, is reported and not sent.
* Database: run `database/migrations/006_stock_push.sql` once (phpMyAdmin > Import).

## Variants without a SKU (matched by Shopify ID)

Many stores have variants with no SKU. OrderPilot now remembers each variant's **Shopify ID** (and its stock item ID), so these variants are imported too, shown with the code `SHOP-<id>`. The ID is also used to match order lines and to send stock changes to Shopify, so no SKU is needed for any of it.

* **Import from Shopify** matches by ID first, then by SKU. An existing SKU is linked, not duplicated.
* If a SKU is added in Shopify later, the next import replaces the `SHOP-...` code with it (same variant, history kept).
* If two Shopify variants share one SKU, the first keeps it and the second gets `<SKU>-<id>`.
* Database: run `database/migrations/007_shopify_variant_ids.sql` once (phpMyAdmin: open the `orderpilot` database, then Import).

## Stock history page

Inventory > **Stock history** lists every stock change: date and time, product, variant (SKU, colour, size), how many were added or removed, the stock after, the source (edited in Inventory, bulk, CSV import, order, Shopify sync...), the note and who did it. By default it shows what was changed in OrderPilot in the last 30 days. Filters: which kind of change, only added / only removed, date range and search. The tiles total units added, removed and net for the current filter, and **Export CSV** downloads the same rows.

## Product title, description and SEO also change Shopify

When Shopify is connected, saving a product in OrderPilot (the Products page row, "SEO CSV > Import", or "Draft SEO text") sends what changed to the Shopify product: **title**, **description**, **meta title** and **meta description**.

* Only changed fields are sent, and an **empty box is never sent**, so it cannot wipe Shopify's text.
* The URL **handle** is never sent (changing it would break links).
* The description is sent as simple paragraphs. If your Shopify description has rich formatting (images, bold, lists), do **not** edit the description in OrderPilot; edit only the title and SEO text.
* Needs the **`write_products`** scope on the Shopify app: add it, release a new version and update the app on the store. Settings > Shopify > Test connection lists any missing permission.
* If Shopify says no, the change waits. The Products page shows "N products not yet updated in Shopify: <reason>" with **Retry now**; the worker retries too.
* A product is linked to Shopify by **Import from Shopify** (it remembers each product's Shopify id).
* Switch off with Settings > Shopify > "Send product title, description and SEO to Shopify" = No.
* Database: run `database/migrations/008_product_push.sql` once (open the `orderpilot` database in phpMyAdmin first, then Import).

## Delhivery stages (same words as the Delhivery panel)

Every shipment shows one stage, on the **Shipments** page (with a filter that also shows how many parcels are in each stage) and under the AWB on the **Orders** list:

| Stage | When |
|---|---|
| Ready to ship | The AWB exists (Delhivery says Manifested / Not Picked) and the parcel has not been collected. |
| Out for pickup | Delhivery says Out for Pickup or Pickup Scheduled / Requested / Assigned. |
| In transit | Collected from your warehouse and on its way (including hub scans). |
| Out for delivery | Delhivery says Out for Delivery or Dispatched. |
| Failed delivery | A failed-delivery (NDR) code, or Undelivered / Attempted. It also appears on the Failed deliveries page. |
| Delivered | Delivered. |
| RTO in transit / RTO delivered | The parcel is coming back to you / it reached you (RTO page, stock goes back when you confirm). |
| Cancelled | The shipment was cancelled. |

An order that is in Shopify but not yet shipped has no AWB, so it simply shows as a normal pending order (the "New" tab in the Delhivery panel). Once you ship it from Delhivery, Delhivery's Shopify app adds the tracking to the Shopify order; the next Shopify sync picks the AWB up and the worker then tracks it. The stage rule is `ShipmentService::stage()` (and `stageCase()` for SQL); `tests/run.php` checks that the two agree.

### If shipments or orders are missing

A normal **Sync now** only reads orders that changed since the last sync. If you switch a connection to another store, the last-sync time is cleared automatically. To look at the last 30 days again (for example shipments that Delhivery's app added to Shopify earlier), press **Re-check 30 days** next to the Shopify connection in Settings. Orders already in OrderPilot are never duplicated. Shipments appear on the Shipments page after the sync, and **Refresh tracking** there brings their Delhivery stage up to date (it needs the Delhivery token in Settings).

## Delhivery One account connection (first step)

Besides the Delhivery API token, Settings can hold a **Delhivery One (account API)** connection. Its values come from the Delhivery One panel under **Settings > API & MCP Setup** (Auth URL, Realm, Client ID, Client secret, MCP URL). Do not click "Generate new token" there: it switches the old token off immediately. Press **Test connection** on the new row: OrderPilot signs in, opens the MCP session and lists the tools your account has (shipment search, failed deliveries, pickups, wallet and so on). `/settings/delhivery-tools?id=<row id>` shows what each tool accepts (no secrets). The sync that pulls all shipments, failed deliveries and remittance is built on that list, so it follows once the real tool list is known.

Database: run `database/migrations/009_delhivery_one.sql` once (open the `orderpilot` database in phpMyAdmin first, then Import).

### Delhivery One sync (all shipments, whether or not Shopify sent them)

On the Delhivery One row in Settings, **Sync shipments** reads shipments changed since the last run from Delhivery's `shipment-search` tool (newest first), and **Re-check 30 days** reads the last 30 days again. The worker and the Shipments page's **Refresh tracking (all)** do the same. Each parcel is matched to an order by its order number (or the Shopify order name saved as the order's reference), created as a shipment if new, and its status moves the order to shipped, delivered or returned exactly like the older tracking. Shipments whose order is not in OrderPilot are listed in the message and not invented. The Client CMS value (`D1_CLIENT_CMS`) is required. Not built yet: failed-delivery actions through Delhivery One, pickups and wallet, and COD remittance (the tool list has no remittance tool, so that needs Delhivery's remittance report file).

