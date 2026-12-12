# OrderPilot

Order management for BabyZone: manual orders, products and customers, GST invoices, Delhivery shipping
(AWB, tracking, failed deliveries, returns to origin), Shopify and WooCommerce order sync,
COD remittance, refunds, returns, reports and CSV import/export.

PHP 8.4 · MariaDB 10.11 · Apache · Bootstrap 5 · Chart.js

## Updating an existing install (your PC)

1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. In the VS Code terminal: `cd C:\xampp\htdocs\OrderPilot` then `git pull origin main`.
3. **Run the database update once.** Open `http://localhost/phpmyadmin`, click `orderpilot`, open the **SQL** tab,
   paste the *contents* of `database/migrations/002_integrations_shipping_sync.sql`, click **Go**.
   Running it twice shows "Duplicate column", which is harmless.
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

`php bin\worker.php all` runs both once by hand. On Linux use cron with the same commands.
The Shipments page also has a **Refresh tracking** button.

## Running the automated tests

1. In phpMyAdmin create an empty database named `orderpilot_test`.
2. PowerShell: `$env:DB_NAME="orderpilot_test"; C:\xampp\php\php.exe tests\run.php`

It empties the database it runs on, so it refuses any name that does not end in `_test`.
Expect `73 passed, 0 failed`.

## Going live (later)

- Use a real server with **HTTPS**, and set `APP_ENV=production` in `.env` (hides error details, uses secure cookies).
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
| `tests/run.php` | Automated checks |
| `storage/logs` | Error log (ignored by Git) |
